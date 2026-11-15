#!/usr/bin/env python3
"""Run Pest in a disposable checkout and PostgreSQL cluster (macOS/Linux, stdlib only).

Usage: python3 -B tests/Support/isolated_postgres.py [--timeout 300] [Pest selection]
The timeout is a TOTAL preparation/start/migrate/test budget; cleanup has a separate
bounded grace period. Unconfirmed/forced PostgreSQL shutdown retains its directory;
SIGKILL/host failure cannot guarantee cleanup. No arguments runs the fixed
phpunit.xml suites. Nothing is installed or committed.
"""

from __future__ import annotations

import argparse
from contextlib import contextmanager
import json
import os
from pathlib import Path
import re
import select
import selectors
import shlex
import shutil
import signal
import socket
import stat
import subprocess
import sys
import tempfile
import time
import xml.etree.ElementTree as ET

ROOT = Path(__file__).resolve().parents[2]
PG_PROGRAMS = ("initdb", "postgres", "psql", "createdb")
LOG_TAIL_BYTES = 8192
LOG_TAIL_LINES = 40
LOG_MAX_FILES = 6
# Only load extensions needed by Laravel/Pest, never user ini/prepend/observer hooks.
PHP_EXTENSIONS = (
    "bcmath", "ctype", "dom", "fileinfo", "filter", "hash", "iconv", "mbstring",
    "openssl", "PDO", "pdo_pgsql", "pgsql", "Phar", "session", "SimpleXML",
    "tokenizer", "xml", "xmlwriter",
)
VALUE_OPTIONS = {"--filter", "--exclude-filter", "--group", "--exclude-group", "--testsuite", "--exclude-testsuite"}
FLAG_OPTIONS = {
    "--compact", "--bail", "--testdox", "--stop-on-failure", "--stop-on-error",
    "--stop-on-warning", "--stop-on-risky", "--stop-on-skipped", "--fail-on-warning",
    "--fail-on-risky", "--fail-on-skipped", "--display-errors", "--display-warnings",
    "--display-deprecations", "--display-skipped", "--display-all-issues",
    "--display-notices", "--display-phpunit-deprecations", "--display-phpunit-notices",
}


class RunnerError(Exception):
    pass


class CommandFailed(RunnerError):
    def __init__(self, label, status):
        super().__init__(f"{label} exited with status {status}.")
        self.status = status if status >= 0 else 128 - status


class Interrupted(Exception):
    def __init__(self, signum):
        self.signum = signum


def positive_seconds(value):
    try:
        seconds = int(value)
    except ValueError:
        raise argparse.ArgumentTypeError("timeout must be a positive integer (seconds)") from None
    if seconds < 1:
        raise argparse.ArgumentTypeError("timeout must be a positive integer (seconds)")
    return seconds


def validate_pest_args(arguments, root=ROOT):
    """Allow selection/reporting, not bootstrap, config, output paths or execution plugins."""
    result = []
    index = 0
    if arguments[:1] == ["--"]:
        arguments = arguments[1:]
    while index < len(arguments):
        arg = arguments[index]
        name, equals, value = arg.partition("=")
        if name in VALUE_OPTIONS:
            if not equals:
                index += 1
                if index >= len(arguments):
                    raise RunnerError(f"{name} requires a value.")
                value = arguments[index]
            if not value:
                raise RunnerError(f"{name} requires a nonempty value.")
            # Keep even option-looking regex/group values inside their own option.
            result.append(name + "=" + value)
        elif arg in FLAG_OPTIONS:
            result.append(arg)
        elif arg.startswith("-"):
            raise RunnerError(
                f"Unsupported Pest argument: {arg}. Only test paths, filters/groups/suites "
                "and reporting/stop flags are accepted; configuration/bootstrap, browser, "
                "parallel, coverage and plugin overrides are forbidden. See --help."
            )
        else:
            path = (root / arg).resolve()
            try:
                relative = path.relative_to(root.resolve())
            except ValueError:
                raise RunnerError("Test paths must stay inside tests/Unit or tests/Feature.") from None
            if (relative.parts[:2] not in [("tests", "Unit"), ("tests", "Feature")]
                    or not path.exists() or (path.is_file() and path.suffix != ".php")):
                raise RunnerError("Test paths must exist inside tests/Unit or tests/Feature.")
            result.append(relative.as_posix())
        index += 1
    return result


def isolated_environment(owned, port, path):
    """Build from scratch: no deployment credentials, PHP ini, observers or PG services."""
    project = owned / "project"
    env = {
        "PATH": path, "HOME": str(owned / "home"), "TMPDIR": str(owned / "tmp"),
        "TMP": str(owned / "tmp"), "TEMP": str(owned / "tmp"),
        "LANG": "C", "LC_ALL": "C", "TZ": "UTC", "CI": "1",
        "APP_ENV": "testing", "APP_KEY": "base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=",
        "APP_DEBUG": "false", "APP_URL": "http://127.0.0.1:8765", "APP_PREVIOUS_KEYS": "",
        "APP_BASE_PATH": str(project), "APP_MAINTENANCE_DRIVER": "file",
        "DB_CONNECTION": "pgsql", "DB_HOST": "127.0.0.1", "DB_PORT": str(port),
        "DB_DATABASE": "belbur_aqua_test", "DB_USERNAME": "postgres", "DB_PASSWORD": "", "DB_URL": "",
        "CACHE_STORE": "array", "MAIL_MAILER": "array", "QUEUE_CONNECTION": "sync",
        "SESSION_DRIVER": "array", "BCRYPT_ROUNDS": "4", "BROADCAST_CONNECTION": "null",
        "PULSE_ENABLED": "false", "TELESCOPE_ENABLED": "false", "NIGHTWATCH_ENABLED": "false",
        "LOG_CHANNEL": "stderr", "LOG_DEPRECATIONS_CHANNEL": "null", "BLAZE_DEBUG": "false",
        "PEST_TIA": "0", "XDEBUG_MODE": "off", "PGCONNECT_TIMEOUT": "2",
        "PGPASSFILE": str(owned / "no-pgpass"), "PGSYSCONFDIR": str(owned / "empty"),
        "PHPRC": str(owned / "php.ini"), "PHP_INI_SCAN_DIR": str(owned / "empty"),
        "LARAVEL_STORAGE_PATH": str(project / "storage"),
        "VIEW_COMPILED_PATH": str(project / "storage/framework/views"),
        "BELBUR_ISOLATED_ROOT": str(project), "BELBUR_ISOLATED_PHP": str(owned / "php-worker"),
    }
    for name, filename in [("CONFIG", "config.php"), ("PACKAGES", "packages.php"),
                           ("SERVICES", "services.php"), ("ROUTES", "routes.php"), ("EVENTS", "events.php")]:
        env[f"APP_{name}_CACHE"] = str(project / "bootstrap/cache" / filename)
    return env


class OwnedDirectory:
    def __init__(self, root):
        parent = root / "storage/framework/testing"
        if parent.resolve() != parent:
            raise RunnerError("storage/framework/testing and its ancestors must not be symlinked.")
        parent.mkdir(mode=0o700, parents=True, exist_ok=True)
        if not parent.is_dir() or parent.resolve() != parent:
            raise RunnerError("storage/framework/testing must be a directory without symlinked ancestors.")
        self.path = Path(tempfile.mkdtemp(prefix="pg-", dir=parent))
        self.identity = self.path.stat().st_ino, self.path.stat().st_dev
        self.closed = False

    def close(self):
        if self.closed:
            return
        stat = self.path.lstat()
        if self.path.is_symlink() or (stat.st_ino, stat.st_dev) != self.identity:
            raise RunnerError("Owned temporary directory changed identity; refusing to delete it.")
        shutil.rmtree(self.path)
        self.closed = True
        print(f"Cleanup: owned temporary directory removed: {self.path}", flush=True)


def prepare_checkout(root, owned):
    """Copies (not hardlinks/symlinks) keep even fixed-path test/vendor artifacts private."""
    project = owned / "project"
    project.mkdir()
    ignored_names = shutil.ignore_patterns(".env", ".env.*", "site.env", ".git", "__pycache__", "*.pyc")

    def ignore(directory, names):
        excluded = set(ignored_names(directory, names))
        if Path(directory) == root / "public":
            # public/storage may point at real uploads; never traverse/copy it.
            excluded.update({"storage", "hot"} & set(names))
        return excluded
    # (lang holds the app's own validation wording: without it one test saw Laravel's default message.)
    for directory in ("app", "bootstrap", "config", "database", "lang", "resources", "routes", "tests", "public", "vendor"):
        if directory == "bootstrap":
            (project / "bootstrap").mkdir()
            for filename in ("app.php", "providers.php"):
                shutil.copy2(root / "bootstrap" / filename, project / "bootstrap" / filename)
        elif directory == "lang" and not (root / directory).is_dir():
            continue  # optional: a project without its own translations
        else:
            shutil.copytree(root / directory, project / directory, ignore=ignore)
    for filename in ("composer.json", "composer.lock", "phpunit.xml"):
        shutil.copy2(root / filename, project / filename)
    # phpdotenv reads this file even with an explicit environment. An absent file
    # produces a suppressed warning that PHPUnit records; never copy the user's .env.
    env_fd = os.open(project / ".env", os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
    os.close(env_fd)
    for relative in ("home", "tmp", "empty", "socket", "project/bootstrap/cache",
                     "project/storage/framework/views", "project/storage/framework/cache/data",
                     "project/storage/framework/sessions", "project/storage/framework/testing",
                     "project/storage/logs", "project/storage/app/private", "project/storage/app/public"):
        (owned / relative).mkdir(parents=True, exist_ok=True, mode=0o700)
    # A stale --only marker must neither narrow this run nor be removed in the real vendor tree.
    for relative in ("vendor/pestphp/pest/.temp/only.lock", ".pest.xml"):
        (project / relative).unlink(missing_ok=True)
    return project


def stop_group(process, first_signal=signal.SIGTERM, grace=2):
    """Reap an ordinary command's process group, not a PostgreSQL cluster."""
    try:
        os.killpg(process.pid, first_signal)
    except ProcessLookupError:
        pass
    try:
        process.wait(timeout=grace)
    except subprocess.TimeoutExpired:
        pass
    # A reaped leader does not imply that its worker processes have exited.
    try:
        os.killpg(process.pid, signal.SIGKILL)
    except ProcessLookupError:
        pass
    process.wait(timeout=2)


def stop_postgres(process, data, log):
    """A dead postmaster/PGID does not prove its setsid() backends have stopped."""
    if process.poll() is None:
        process.send_signal(signal.SIGINT)
    try:
        status = process.wait(timeout=8)
    except subprocess.TimeoutExpired:
        process.kill()
        try:
            process.wait(timeout=2)
        except subprocess.TimeoutExpired:
            pass
        raise RunnerError("PostgreSQL fast shutdown timed out; SIGKILL was requested for the postmaster, but process/backend shutdown remains unconfirmed.") from None
    if status != 0:
        raise RunnerError(f"PostgreSQL postmaster exited with status {status}; backend shutdown is unconfirmed.")
    if data is None or log is None or not data.is_dir():
        raise RunnerError("PostgreSQL clean-shutdown state is unavailable.")
    pidfile = data / "postmaster.pid"
    if pidfile.exists() or pidfile.is_symlink():
        raise RunnerError("PostgreSQL postmaster.pid remains after exit; cluster shutdown is unconfirmed.")
    with log.open(encoding="utf-8", errors="replace") as stream:
        if not any(line.rstrip().endswith("LOG:  database system is shut down") for line in stream):
            raise RunnerError("PostgreSQL clean-shutdown log marker is absent; cluster shutdown is unconfirmed.")
    print("Cleanup: PostgreSQL clean exit and shutdown state confirmed.", flush=True)


def write_all(fd, data, check_deadline):
    """Forward bytes through the parent's descriptor, including partial/nonblocking writes."""
    pending = memoryview(data)
    while pending:
        check_deadline()
        try:
            if not select.select([], [fd], [], 0.1)[1]:
                continue
            # POSIX's minimum PIPE_BUF: do not fill a backpressured parent pipe.
            written = os.write(fd, pending[:512])
        except (InterruptedError, BlockingIOError):
            continue
        if written <= 0:
            raise OSError(f"Output descriptor {fd} made no write progress.")
        pending = pending[written:]


class Processes:
    def __init__(self, cwd, env, deadline):
        self.cwd, self.env, self.deadline = cwd, env, deadline
        self.postgres = None
        self.pgdata = None
        self.pglog = None
        self.active = None

    def remaining(self, limit):
        remaining = min(limit, self.deadline - time.monotonic())
        if remaining <= 0:
            raise TimeoutError("Total isolated test timeout exceeded.")
        return remaining

    def check_postgres(self):
        if self.postgres is not None and self.postgres.poll() is not None:
            raise RunnerError("Owned PostgreSQL child exited; refusing further database work.")

    def pump_output(self, process, end, label, capture):
        pieces = []
        drain_end = None

        def check_deadline():
            self.check_postgres()
            if time.monotonic() >= end:
                raise TimeoutError(f"{label} exceeded its bounded runtime.")

        with selectors.DefaultSelector() as ready:
            for pipe, destination in ((process.stdout, 1), (process.stderr, 2)):
                if pipe is not None:
                    os.set_blocking(pipe.fileno(), False)
                    ready.register(pipe, selectors.EVENT_READ, destination)
            while True:
                check_deadline()
                status = process.poll()
                if status is not None:
                    if not ready.get_map():
                        break
                    if drain_end is None:
                        drain_end = min(end, time.monotonic() + 0.5)
                    if time.monotonic() >= drain_end:
                        print(f"{label}: bounded drain ended; not waiting for descendant output/EOF.", file=sys.stderr, flush=True)
                        break
                    # The leader's bytes are already queued. Never wait for an
                    # orphan writer to close its pipe after the leader exits.
                    events = ready.select(0)
                    if not events:
                        print(f"{label}: output pipes remain open after exit; not waiting for descendant EOF.", file=sys.stderr, flush=True)
                        break
                elif ready.get_map():
                    events = ready.select(max(0, min(0.2, end - time.monotonic())))
                else:
                    try:
                        process.wait(timeout=max(0, min(0.2, end - time.monotonic())))
                    except subprocess.TimeoutExpired:
                        pass
                    continue
                for key, _ in events:
                    check_deadline()
                    try:
                        chunk = os.read(key.fd, 65536)
                    except (InterruptedError, BlockingIOError):
                        continue
                    if not chunk:
                        ready.unregister(key.fileobj)
                    elif capture:
                        pieces.append(chunk)
                    else:
                        write_all(key.data, chunk, check_deadline)
        return b"".join(pieces)

    def run(self, label, args, limit, capture=False, check=True, announce=True):
        self.check_postgres()
        end = time.monotonic() + self.remaining(limit)
        if announce:
            print(f"\n{label}: {shlex.join([str(arg) for arg in args])}", flush=True)
        process = None
        try:
            with defer_signals() as restore_child_mask:
                process = subprocess.Popen(
                    [str(arg) for arg in args], cwd=self.cwd, env=self.env, stdin=subprocess.DEVNULL,
                    stdout=subprocess.PIPE, stderr=subprocess.STDOUT if capture else subprocess.PIPE,
                    bufsize=0, start_new_session=True, preexec_fn=restore_child_mask,
                )
                self.active = process
            output = self.pump_output(process, end, label, capture)
            text = output.decode("utf-8", "replace")
            if check and process.returncode:
                if text:
                    print(text, file=sys.stderr, end="" if text.endswith("\n") else "\n")
                raise CommandFailed(label, process.returncode)
            return process.returncode, text
        finally:
            if process is not None:
                try:
                    stop_group(process)
                    self.active = None
                finally:
                    for pipe in (process.stdout, process.stderr):
                        if pipe is not None:
                            pipe.close()

    def start_postgres(self, args, owned, log):
        self.pgdata = owned / "pgdata"
        self.pglog = owned / "postgres.log"
        with defer_signals() as restore_child_mask:
            self.postgres = subprocess.Popen(
                [str(arg) for arg in args], cwd=self.cwd, env=self.env, stdin=subprocess.DEVNULL,
                stdout=log, stderr=subprocess.STDOUT, start_new_session=True, preexec_fn=restore_child_mask,
            )

    def close(self):
        try:
            if self.active is not None:
                stop_group(self.active)
                self.active = None
        finally:
            if self.postgres is not None:
                stop_postgres(self.postgres, self.pgdata, self.pglog)


def discover_binaries(processes, inherited):
    path = inherited.get("PATH", os.defpath)
    php = shutil.which("php", path=path)
    if not php:
        raise RunnerError("PHP CLI not found on PATH; install the project's required PHP/extensions first.")
    explicit = inherited.get("PG_BINDIR")
    if explicit:
        directories = [Path(explicit).expanduser().resolve()]
    else:
        initdb = shutil.which("initdb", path=path)
        directories = [Path(initdb).resolve().parent] if initdb else []
        if not directories or not all(os.access(directories[0] / name, os.X_OK) for name in PG_PROGRAMS):
            pg_config = shutil.which("pg_config", path=path)
            if pg_config:
                _, bindir = processes.run("Discover PostgreSQL binaries", [pg_config, "--bindir"], 5, capture=True)
                directories.append(Path(bindir.strip()))
    for directory in directories:
        if all((directory / name).is_file() and os.access(directory / name, os.X_OK) for name in PG_PROGRAMS):
            return Path(php).absolute(), {name: directory / name for name in PG_PROGRAMS}
    raise RunnerError("PostgreSQL binaries missing: need initdb, postgres, psql and createdb. Add their directory to PATH, expose pg_config on PATH, or set PG_BINDIR. No service is installed or existing role changed.")


def configure_php(processes, php, owned, env):
    probe = "echo json_encode(['extensions'=>get_loaded_extensions(), 'extension_dir'=>ini_get('extension_dir')]);"
    _, output = processes.run("Inspect PHP without user configuration", [php, "-n", "-r", probe], 10, capture=True)
    try:
        info = json.loads(output)
        loaded = {name.lower() for name in info["extensions"]}
        extension_dir = Path(info["extension_dir"])
    except (ValueError, KeyError, TypeError):
        raise RunnerError("Could not inspect PHP extensions without user ini configuration.") from None
    directives = []
    for name in PHP_EXTENSIONS:
        if name.lower() not in loaded:
            extension = extension_dir / (name.lower() + ".so")
            if not extension.is_file():
                raise RunnerError(f"PHP needs extension {name}; not built in and missing {extension}. Install it for this PHP CLI. User/Herd ini files are deliberately not imported.")
            directives.append("extension=" + json.dumps(str(extension), ensure_ascii=False))
    values = {
        "auto_prepend_file": str(owned / "project/tests/Support/isolated-bootstrap.php"),
        "auto_append_file": "", "sys_temp_dir": str(owned / "tmp"),
        "error_log": str(owned / "php-errors.log"), "display_errors": "stderr",
        "log_errors": "1", "variables_order": "EGPCS", "memory_limit": "512M",
        "opcache.enable_cli": "0", "zend.assertions": "1", "output_buffering": "0",
    }
    directives.extend(key + "=" + json.dumps(value, ensure_ascii=False) for key, value in values.items())
    (owned / "php.ini").write_text("\n".join(directives) + "\n")
    # Existing concurrency tests deliberately pass only APP_ENV to proc_open. Their
    # namespaced PHP_BINARY resolves to this launcher, restoring the SAME clean env/ini.
    launcher = "#!/bin/sh\nexec /usr/bin/env -i " + " ".join(shlex.quote(f"{key}={value}") for key, value in env.items())
    launcher += " " + shlex.join([str(php), "-c", str(owned / "php.ini")]) + ' "$@"\n'
    (owned / "php-worker").write_text(launcher)
    (owned / "php-worker").chmod(0o700)
    return [str(php), "-c", str(owned / "php.ini")]


def verify_server(processes, pg, owned, port, retry=False):
    args = [pg["psql"], "-X", "--no-password", "-h", "127.0.0.1", "-p", str(port),
            "-U", "postgres", "-d", "postgres", "-At", "-c", "SHOW data_directory"]
    end = time.monotonic() + processes.remaining(30 if retry else 5)
    while True:
        status, output = processes.run("Verify owned PostgreSQL identity", args, 4, capture=True, check=False, announce=False)
        if status == 0:
            if output.strip() != str(owned / "pgdata"):
                raise RunnerError("PostgreSQL data_directory mismatch; refusing database creation/migrations/tests.")
            return
        if not retry or time.monotonic() >= end:
            raise RunnerError("Owned PostgreSQL did not become ready; no database mutation attempted.")
        time.sleep(0.1)


def summarize(report):
    if not report.is_file():
        raise RunnerError("Pest completed without a JUnit report; test execution is unverified.")
    try:
        cases = list(ET.parse(report).iter("testcase"))
    except ET.ParseError:
        raise RunnerError("Pest produced an invalid JUnit report.") from None
    failures = sum(len(case.findall("failure")) + len(case.findall("error")) for case in cases)
    skipped = sum(case.find("skipped") is not None for case in cases)
    assertions = sum(int(case.get("assertions", "0")) for case in cases)
    print(f"Verified JUnit: {len(cases)} tests; {len(cases) - skipped - failures} passed; {skipped} skipped; {failures} failures/errors; {assertions} assertions.", flush=True)
    if not cases or failures:
        raise RunnerError("Pest's JUnit report contains no tests or reports failures/errors.")


def print_issue_events(events):
    """PHPUnit 13's verbose event logger indents multiline record continuations."""
    count = 0
    selected = False
    with events.open(encoding="utf-8", errors="replace") as stream:
        for line in stream:
            if not line[:1].isspace():
                # Exclude the test ID/message: a test named 'Warning' is not an issue.
                category = line.split("(", 1)[0]
                selected = (" Triggered " in category and any(
                    word in category for word in (" Warning", " Deprecation", " Notice", " Error")
                )) or any(word in category for word in (
                    "Test Considered Risky", "Test Failed", "Test Errored", "Test Marked Incomplete", "Test Skipped",
                ))
                if selected:
                    count += 1
            if selected:
                print(line, end="", flush=True)
    print(f"PHPUnit issue events: {count} (includes suppressed/baseline-marked issues; raw exit status remains authoritative).", flush=True)


def pest_diagnostics(report, events, status):
    """Diagnostics must not replace a failing Pest process's original exit status."""
    print(f"\nRaw Pest exit status: {status if status is not None else 'interrupted/incomplete'}", flush=True)
    summary_error = None
    try:
        summarize(report)
    except (RunnerError, OSError, ValueError) as error:
        summary_error = error
        print(f"JUnit diagnostics: {error}", file=sys.stderr, flush=True)
    print("PHPUnit event diagnostics (before temporary files are removed):", flush=True)
    try:
        print_issue_events(events)
    except OSError as error:
        print(f"PHPUnit event diagnostics unavailable: {error}", file=sys.stderr, flush=True)
    if status and summary_error is None:
        print("JUnit has no test failures, but Pest exited nonzero. Check the issue events and runner policy; --fail-on-warning is not relaxed.", flush=True)
    return summary_error


def emit_diagnostic(message):
    try:
        print(message, file=sys.stderr, flush=True)
    except (OSError, ValueError):
        # A broken diagnostic destination must not replace the command's status.
        pass


def read_owned_log_tail(owned, path):
    copied_logs = owned / "project/storage/logs"
    if (path not in (owned / "php-errors.log", owned / "postgres.log")
            and not (path.parent == copied_logs and path.suffix == ".log")):
        raise RunnerError("Refusing a diagnostic path outside the owned log allowlist.")
    if owned.resolve() != owned or path.resolve() != path:
        raise RunnerError("Skipping symlinked diagnostic path; no original log/environment file read.")
    metadata = path.lstat()
    if not stat.S_ISREG(metadata.st_mode) or metadata.st_nlink != 1:
        raise RunnerError("Skipping non-regular or multiply-linked diagnostic file.")
    fd = os.open(path, os.O_RDONLY | os.O_NONBLOCK | os.O_NOFOLLOW)
    with os.fdopen(fd, "rb") as stream:
        metadata = os.fstat(stream.fileno())
        if not stat.S_ISREG(metadata.st_mode) or metadata.st_nlink != 1:
            raise RunnerError("Skipping non-regular or multiply-linked diagnostic file.")
        offset = max(0, metadata.st_size - LOG_TAIL_BYTES)
        stream.seek(offset)
        data = stream.read(LOG_TAIL_BYTES)
    if offset:
        # Do not print a fragment whose credential field name may precede the tail.
        data = data.partition(b"\n")[2]
    lines = data.decode("utf-8", "replace").splitlines()
    truncated = bool(offset or len(lines) > LOG_TAIL_LINES)
    text = "\n".join(lines[-LOG_TAIL_LINES:])
    sensitive = re.compile(
        r'''(?i)(["']?\b(?:APP_KEY|APP_PREVIOUS_KEYS|DB_PASSWORD|DB_URL|(?:current_|new_)?password(?:_confirmation)?|(?:access_|refresh_)?token|secret|authorization|api[_-]?key)\b["']?\s*[:=]\s*)(?:(?:Bearer|Basic)\s+[^\s,;}\r\n]+|"[^"\r\n]*"|'[^'\r\n]*'|[^\s,;}\r\n]+)'''
    )
    return sensitive.sub(lambda match: match.group(1) + "[REDACTED]", text), truncated


def owned_failure_diagnostics(owned, stage, error):
    """Bounded, best-effort diagnostics from THIS run, never the original checkout."""
    emit_diagnostic(f"\nOwned-run failure diagnostics: {stage}: {type(error).__name__}: {error}")
    if owned is None:
        emit_diagnostic("No owned run directory was allocated; no original logs or environment files were inspected.")
        return
    if owned.resolve() != owned or not owned.is_dir():
        emit_diagnostic("Owned run directory is missing/symlinked; refusing diagnostic reads.")
        return
    paths = [owned / "php-errors.log", owned / "postgres.log"]
    copied_logs = owned / "project/storage/logs"
    try:
        if copied_logs.resolve() != copied_logs:
            emit_diagnostic("Skipping symlinked copied storage/logs directory.")
        elif copied_logs.is_dir():
            names = []
            with os.scandir(copied_logs) as entries:
                for index, entry in enumerate(entries):
                    if index >= 32:
                        emit_diagnostic("Copied log-directory scan limited to 32 entries.")
                        break
                    if entry.name.endswith(".log"):
                        names.append(entry.name)
            names.sort(key=lambda name: (name != "laravel.log", name))
            paths.extend(copied_logs / name for name in names[:LOG_MAX_FILES - 2])
    except OSError as diagnostic_error:
        emit_diagnostic(f"Could not list owned copied logs: {diagnostic_error}")
    printed = 0
    php_printed = 0
    for path in paths[:LOG_MAX_FILES]:
        try:
            text, truncated = read_owned_log_tail(owned, path)
        except FileNotFoundError:
            continue
        except (OSError, RunnerError) as diagnostic_error:
            emit_diagnostic(f"Could not read owned log {path.relative_to(owned)}: {diagnostic_error}")
            continue
        if text:
            printed += 1
            if path != owned / "postgres.log":
                php_printed += 1
            suffix = " (bounded tail; earlier content omitted)" if truncated else ""
            emit_diagnostic(f"--- owned {path.relative_to(owned)}{suffix} ---\n{text}")
    if not printed:
        emit_diagnostic("No readable owned log output found. PHP may have exited before logging; child stdout/stderr are piped through parent descriptors 1/2. No original .env/logs were inspected.")
    elif not php_printed and ("PHP" in stage or stage in ("Guarded migrations", "Pest")):
        emit_diagnostic("No readable owned PHP/Laravel log output found. PHP may have exited before logging; PostgreSQL output above is not a PHP error report. Child stdout/stderr are piped through parent descriptors 1/2.")


def check_socket_path(owned, port):
    if len(os.fsencode(str(owned / "socket" / f".s.PGSQL.{port}"))) >= 104:
        raise RunnerError("Checkout path is too long for a private Unix socket; use a shorter checkout path.")


def execute(root, arguments, timeout, inherited):
    print("Isolated runner: piped-stdio-v2 (failure logs enabled).", flush=True)
    owned = None
    processes = None
    log = None
    stage = "Preflight"
    try:
        if os.geteuid() == 0:
            raise RunnerError("initdb cannot run as root. Run test:isolated as an unprivileged OS user; do not change roles on an existing PostgreSQL server.")
        for relative in ("vendor/autoload.php", "vendor/bin/pest", "public/build/manifest.json"):
            if not (root / relative).is_file():
                raise RunnerError(f"Missing {relative}; finish dependency installation/build before this command.")
        if (root / "public/hot").exists():
            raise RunnerError("public/hot exists. Stop Vite and resolve it yourself; this runner never clears user files.")
        stage = "Allocate owned run directory"
        # Record ownership before delivering a signal received during mkdtemp/spawn.
        with defer_signals():
            owned = OwnedDirectory(root)
        deadline = time.monotonic() + timeout
        with socket.socket(socket.AF_INET, socket.SOCK_STREAM) as reservation:
            reservation.bind(("127.0.0.1", 0))
            port = reservation.getsockname()[1]
        if port == 5432:
            raise RunnerError("Refusing to use the existing PostgreSQL port 5432.")
        check_socket_path(owned.path, port)
        env = isolated_environment(owned.path, port, inherited.get("PATH", os.defpath))
        for directory in ("home", "tmp", "empty"):
            (owned.path / directory).mkdir(mode=0o700)
        processes = Processes(root, env, deadline)
        stage = "Discover binaries"
        php, pg = discover_binaries(processes, inherited)
        stage = "Prepare isolated checkout"
        print(f"Preparing isolated checkout/dependencies in {owned.path} (no .env or existing storage/cache copied).", flush=True)
        project = prepare_checkout(root, owned.path)
        processes.cwd = project
        stage = "Inspect/configure isolated PHP"
        php_args = configure_php(processes, php, owned.path, env)
        stage = "Initialize disposable PostgreSQL"
        processes.run("Initialize disposable PostgreSQL", [pg["initdb"], "-D", owned.path / "pgdata", "-U", "postgres", "--auth-local=trust", "--auth-host=trust", "--encoding=UTF8", "--locale=C", "--no-instructions"], 30)
        log = (owned.path / "postgres.log").open("wb")
        stage = "Start/verify disposable PostgreSQL"
        processes.start_postgres(
            [pg["postgres"], "-D", owned.path / "pgdata", "-h", "127.0.0.1", "-p", str(port),
             "-k", owned.path / "socket", "-c", "unix_socket_permissions=0700", "-c", "logging_collector=off"],
            owned.path, log,
        )
        verify_server(processes, pg, owned.path, port, retry=True)
        # Creating via the private socket also avoids a TCP port-reuse race after verification.
        stage = "Create dedicated test database"
        processes.run("Create dedicated test database", [pg["createdb"], "-h", owned.path / "socket", "-p", str(port), "-U", "postgres", "--no-password", "--maintenance-db=postgres", "belbur_aqua_test"], 10)
        verify_server(processes, pg, owned.path, port)
        stage = "Guarded migrations"
        processes.run("Guarded migrations", php_args + ["tests/Browser/setup.php", "migrate"], 60)
        verify_server(processes, pg, owned.path, port)
        stage = "Pest"
        report = owned.path / "junit.xml"
        events = owned.path / "phpunit-events.log"
        pest_args = php_args + [
            "vendor/bin/pest", "--configuration=phpunit.xml", "--no-tia", "--no-coverage", "--colors=never",
            "--do-not-record-test-run-history", "--display-all-issues",
            "--cache-directory=" + str(owned.path / "pest-cache"), "--log-junit=" + str(report),
            "--log-events-text=" + str(events), "--with-telemetry",
        ] + arguments
        try:
            status, _ = processes.run("Pest", pest_args, timeout, check=False)
        except BaseException:
            pest_diagnostics(report, events, None)
            raise
        summary_error = pest_diagnostics(report, events, status)
        if status:
            raise CommandFailed("Pest", status)
        if summary_error is not None:
            raise RunnerError(f"Pest execution could not be verified: {summary_error}")
        return 0
    except BaseException as error:
        try:
            owned_failure_diagnostics(owned.path if owned is not None else None, stage, error)
        except Exception as diagnostic_error:
            emit_diagnostic(f"Owned diagnostic collection failed without replacing the original result: {diagnostic_error}")
        raise
    finally:
        # Keep an existing test failure/timeout/signal status even if PG cleanup is uncertain.
        original_error = sys.exc_info()[1]
        with cleanup_signals():
            shutdown_confirmed = True
            try:
                if processes is not None:
                    processes.close()
            except Exception as error:
                shutdown_confirmed = False
                message = (
                    f"Could not confirm cluster/child shutdown: {error}\nRetained owned directory: {owned.path}\n"
                    f"Inspect {owned.path / 'postgres.log'} and {owned.path / 'pgdata/postmaster.pid'}. "
                    "PostgreSQL backends can escape the postmaster process group. Independently verify/stop "
                    "processes for this data directory before removing it; a dead postmaster is not sufficient."
                )
                print(message, file=sys.stderr, flush=True)
                if original_error is None:
                    raise RunnerError("Shutdown unconfirmed; owned cluster directory retained.") from error
            finally:
                if log is not None:
                    log.close()
            if owned is not None and shutdown_confirmed:
                owned.close()


@contextmanager
def defer_signals():
    """Do not lose ownership if an interrupt arrives between spawn and assignment."""
    previous = signal.pthread_sigmask(signal.SIG_BLOCK, {signal.SIGINT, signal.SIGTERM, signal.SIGALRM})
    def restore_child_mask():
        # preexec_fn is intentional: this POSIX runner is single-threaded. Exec
        # preserves signal masks, so undo only our temporary block in each child.
        signal.pthread_sigmask(signal.SIG_SETMASK, previous)

    try:
        yield restore_child_mask
    finally:
        signal.pthread_sigmask(signal.SIG_SETMASK, previous)


@contextmanager
def cleanup_signals():
    saved = {sig: signal.signal(sig, signal.SIG_IGN) for sig in (signal.SIGINT, signal.SIGTERM, signal.SIGALRM)}
    signal.setitimer(signal.ITIMER_REAL, 0)
    try:
        yield
    finally:
        for sig, handler in saved.items():
            signal.signal(sig, handler)


@contextmanager
def bounded_signals(timeout):
    def handler(signum, frame):
        if signum == signal.SIGALRM:
            raise TimeoutError(f"Total isolated test timeout ({timeout}s) exceeded.")
        raise Interrupted(signum)
    saved = {sig: signal.signal(sig, handler) for sig in (signal.SIGINT, signal.SIGTERM, signal.SIGALRM)}
    signal.setitimer(signal.ITIMER_REAL, timeout)
    try:
        yield
    finally:
        signal.setitimer(signal.ITIMER_REAL, 0)
        for sig, previous in saved.items():
            signal.signal(sig, previous)


def main(argv=None):
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter,
        epilog="PG discovery: PG_BINDIR override, otherwise PATH then pg_config --bindir. Allowed Pest value options: " + ", ".join(sorted(VALUE_OPTIONS)) + ". Allowed Pest flags: " + ", ".join(sorted(FLAG_OPTIONS)) + ". Selection paths: tests/Unit or tests/Feature. JUnit and issue events are printed before cleanup. Forced/nonzero/unverified PostgreSQL shutdown retains the owned directory for manual verification. SIGKILL/host failure cannot guarantee cleanup.")
    parser.add_argument("--timeout", type=positive_seconds, default=300, help="total preparation/start/migrate/test timeout in seconds (default: 300); cleanup adds a bounded grace period")
    args, forwarded = parser.parse_known_args(argv)
    try:
        forwarded = validate_pest_args(forwarded)
        with bounded_signals(args.timeout):
            return execute(ROOT, forwarded, args.timeout, os.environ)
    except CommandFailed as error:
        print(f"isolated: {error}", file=sys.stderr)
        return error.status
    except TimeoutError as error:
        print(f"isolated: {error}", file=sys.stderr)
        return 124
    except Interrupted as error:
        print(f"isolated: interrupted by {signal.Signals(error.signum).name}; see cleanup status above.", file=sys.stderr)
        return 128 + error.signum
    except (RunnerError, OSError) as error:
        print(f"isolated: {error}", file=sys.stderr)
        return 1


if __name__ == "__main__":
    sys.exit(main())
