#!/usr/bin/env python3
"""Pre-migration LOCAL backup gate; Python 3.11+, PHP CLI/PDO_PGSQL, native PostgreSQL 18.

PARENT REVIEW/RUN ONLY (this file does nothing on import):
  python3 -B tests/Support/customer_import_backup.py --approve-local-a2b --timeout 900
  python3 -B -m unittest discover -s tests/Support -p customer_import_backup_tests.py

Run standalone from the real local environment, NOT through test:isolated, PHPUnit,
Artisan or a runner that sets APP_ENV=testing. Never override a rejected environment
just to make this gate pass. PHP is discovered on PATH; PG_BINDIR, otherwise PATH /
pg_config --bindir, selects ONE native binary directory. All PG binaries must match
both servers' exact server_version_num, not just the major version. No installation,
service management, migration, workbook access, customer writes or source DDL occurs.
Only exit 0 AND a valid signed manifest permit the parent to proceed with migrations.
This does not run, schedule, or mechanically interlock any parent migration command.

Artifacts: storage/app/private/customer-import-backups/<UTC>-<uuid>.dump and
<UTC>-<uuid>.manifest.json. These contain personal data / table names respectively;
keep them private and retain the APP_KEY separately to authenticate manifests.
The backup tree is 0700, files 0600, exclusively created without following symlinks.
Existing ancestors are never chmodded, reset or removed. A dump without a complete,
valid signed manifest is NOT verified; failed/partial dumps deliberately remain.
An uncertain cluster shutdown retains its exclusively owned /private/tmp/cib-* tree.
No command output, SQL errors, exception messages, credentials or row values are
forwarded to the terminal or logs. The owned server's output is discarded, not logged.

Audit / limitations:
* Laravel's LoadEnvironmentVariables + LoadConfiguration only; no application kernel,
  bootstrap/app.php or provider boot. Cached configuration is respected, not cleared;
  nonlocal environment, DB URLs, read/write replicas and unsupported options fail.
  Source PHP receives only inherited APP_*/DB_* overrides plus DATABASE_URL; other
  configuration variables come from Laravel's selected .env/config cache. Custom
  configuration deriving DB settings from other process variables is unsupported.
* Only belbur_aqua_dev over numeric loopback is approved (localhost pins 127.0.0.1).
  PDO and independently psql must agree on database/user/system ID/data directory/
  address/port/version and repeatable-read/read-only state. The local DB role needs
  pg_control_system/data_directory access, all-table SELECT and dump privileges.
  RLS is never used to silently filter a backup: row_security=off fails if it cannot
  be bypassed. Foreign servers/tables, subscriptions, custom tablespaces and extensions
  outside a small local-only allowlist are rejected. UTF8 is required.
* The PDO exporter stays alive through pg_dump and ALL source hashes. Each reader
  imports that same snapshot. Source ACCESS SHARE locks block DROP/ALTER, not normal
  writers. Pause application writes/jobs AND schema changes before running this gate
  and keep them paused until parent migrations finish. PostgreSQL sequence counters
  are NOT MVCC; table hashes do not attest sequence counters or large-object bytes.
  The complete archive still restores those objects, owners, ACLs, indexes,
  constraints and triggers; no restore sections or ownership/ACLs are skipped.
* Hash format v1 is ordered PostgreSQL JSONB text in COPY text framing, UTF8, UTC,
  ISO dates, postgres intervals, hex bytea, extra_float_digits=3, C sort collation.
  COPY escapes embedded newlines, so each physical line is exactly one row. Duplicate
  rows are retained. ONLY scans each physical table once; partitioned parents have
  zero physical rows, leaves are verified separately. Materialized views are also
  hashed; their normal pg_restore refresh must reproduce the same contents.
* Constraint/trigger definitions and enabled/validation states get an additional
  streaming fingerprint. This is not a formal comparison of every schema object.
  PostgreSQL extensions, config PHP, type-output functions and archived DDL must be
  trusted local code. An isolated cluster is NOT an OS sandbox for malicious SQL.
* Source passwords travel in a private PHP->Python pipe and source libpq child
  environments (never argv, files, console or owned-cluster environments). Same-UID /
  privileged process inspection and Python memory are not secret-erasure boundaries.
  Core dumps are disabled. Killing the parent/host cannot guarantee cleanup; pipe EOF
  and idle-in-transaction timeout release the source snapshot. Review retained owned
  clusters manually; never delete a data directory based only on a dead PID.
* Manifest HMAC-SHA256 authenticates canonical ASCII JSON with a domain separator
  using the effective 32-byte Laravel APP_KEY (base64 decoded when appropriate).
  It is an authenticity check, not encryption, off-machine durability or protection
  against someone who already possesses APP_KEY. APP_KEY rotation needs key retention.
"""

from __future__ import annotations

import argparse
import base64
from contextlib import contextmanager
from datetime import datetime, timezone
import hashlib
import hmac
import ipaddress
import json
import os
from pathlib import Path
import re
import resource
import selectors
import shutil
import signal
import stat
import subprocess
import sys
import time
import uuid

ROOT = Path(__file__).absolute().parents[2]
HELPER = ROOT / "tests/Support/customer_import_backup_config.php"
PROTOCOL = "customer-import-backup/v1"
HMAC_DOMAIN = b"belbur-aqua/customer-import-backup/manifest/v1\x00"
PG_PROGRAMS = ("initdb", "postgres", "psql", "pg_dump", "pg_restore", "pg_controldata")
PHP_EXTENSIONS = ("bcmath", "ctype", "dom", "fileinfo", "filter", "hash", "iconv", "mbstring",
                  "openssl", "PDO", "pdo_pgsql", "Phar", "session", "SimpleXML", "tokenizer", "xml", "xmlwriter")
TARGET_DB = "customer_import_backup_verify"
SOCKET_PORT = 65432
MAX_CAPTURE = 16 * 1024 * 1024
DIR_FLAGS = os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW

IDENTITY_SQL = """
SELECT json_build_object(
    'database', current_database(),
    'database_oid', (SELECT oid::text FROM pg_database WHERE datname = current_database()),
    'session_user', session_user,
    'current_user', current_user,
    'server_address', inet_server_addr()::text,
    'server_port', inet_server_port(),
    'server_version_num', current_setting('server_version_num')::int,
    'system_identifier', (SELECT system_identifier::text FROM pg_control_system()),
    'data_directory', current_setting('data_directory'),
    'encoding', getdatabaseencoding(),
    'in_recovery', pg_is_in_recovery(),
    'transaction_read_only', current_setting('transaction_read_only'),
    'transaction_isolation', current_setting('transaction_isolation'),
    'listen_addresses', current_setting('listen_addresses'),
    'socket_directories', current_setting('unix_socket_directories')
)::text;
"""
TABLES_SQL = """
SELECT coalesce(json_agg(json_build_object(
    'schema', n.nspname, 'table', c.relname, 'kind', c.relkind::text
) ORDER BY n.nspname COLLATE "C", c.relname COLLATE "C"), '[]'::json)::text
FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
WHERE n.nspname !~ '^pg_' AND n.nspname <> 'information_schema'
  AND c.relkind IN ('r', 'p', 'm', 'f');
"""
SCHEMA_COPY_SQL = """
COPY (
    SELECT item::text FROM (
        SELECT jsonb_build_array('constraint', n.nspname, c.relname, k.conname,
            k.contype::text, k.convalidated, k.condeferrable, k.condeferred,
            pg_get_constraintdef(k.oid, false)) AS item
        FROM pg_constraint k JOIN pg_class c ON c.oid = k.conrelid
            JOIN pg_namespace n ON n.oid = c.relnamespace
        WHERE n.nspname !~ '^pg_' AND n.nspname <> 'information_schema'
        UNION ALL
        SELECT jsonb_build_array('trigger', n.nspname, c.relname, t.tgname,
            t.tgenabled::text, pg_get_triggerdef(t.oid, false))
        FROM pg_trigger t JOIN pg_class c ON c.oid = t.tgrelid
            JOIN pg_namespace n ON n.oid = c.relnamespace
        WHERE NOT t.tgisinternal AND n.nspname !~ '^pg_' AND n.nspname <> 'information_schema'
    ) definitions ORDER BY item::text COLLATE "C"
) TO STDOUT WITH (FORMAT text, ENCODING 'UTF8');
"""


class SafetyError(Exception):
    pass


class CommandFailed(Exception):
    pass


class CleanupUnconfirmed(Exception):
    pass


def require(condition):
    if not condition:
        raise SafetyError()


def utc_now():
    return datetime.now(timezone.utc).isoformat(timespec="microseconds").replace("+00:00", "Z")


def canonical_json(value):
    return json.dumps(value, sort_keys=True, separators=(",", ":"), ensure_ascii=True, allow_nan=False).encode("ascii")


def decode_app_key(value):
    require(isinstance(value, str))
    key = base64.b64decode(value[7:], validate=True) if value.startswith("base64:") else value.encode("utf-8")
    require(len(key) == 32)
    return key


def signed_manifest(payload, key):
    return {"payload": payload, "signature": {
        "algorithm": "HMAC-SHA256", "domain": HMAC_DOMAIN[:-1].decode("ascii"),
        "value": hmac.new(key, HMAC_DOMAIN + canonical_json(payload), hashlib.sha256).hexdigest(),
    }}


def verify_manifest(document, key):
    """Pure helper for parent audit; caller must also rehash the referenced archive."""
    if not isinstance(document, dict) or set(document) != {"payload", "signature"}:
        return False
    expected = signed_manifest(document["payload"], key)["signature"]
    actual = document["signature"]
    return (isinstance(actual, dict) and set(actual) == set(expected)
            and actual.get("algorithm") == expected["algorithm"] and actual.get("domain") == expected["domain"]
            and isinstance(actual.get("value"), str) and hmac.compare_digest(actual["value"], expected["value"]))


def identifier(value):
    require(isinstance(value, str) and value != "" and "\x00" not in value)
    return '"' + value.replace('"', '""') + '"'


def literal(value):
    require(isinstance(value, str) and "\x00" not in value)
    return "'" + value.replace("'", "''") + "'"


def safe_leaf(value):
    require(isinstance(value, str) and re.fullmatch(r"[A-Za-z0-9][A-Za-z0-9_.-]{0,160}", value) is not None
            and ".." not in value)
    return value


def pg_version(output):
    match = re.search(rb"\(PostgreSQL\) (18)\.(\d+)(?:\s|$)", output)
    require(match is not None)
    return int(match[1]) * 10000 + int(match[2])


def validated_tables(value):
    require(isinstance(value, list))
    seen = set()
    for table in value:
        require(isinstance(table, dict) and set(table) == {"schema", "table", "kind"})
        identifier(table["schema"])
        identifier(table["table"])
        require(not table["schema"].startswith("pg_") and table["schema"] != "information_schema")
        require(table["kind"] in ("r", "p", "m"))
        pair = table["schema"], table["table"]
        require(pair not in seen)
        seen.add(pair)
    return value


def read_transaction(sql, snapshot=None):
    prefix = "BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY;\n"
    if snapshot is not None:
        require(isinstance(snapshot, str) and re.fullmatch(r"[0-9A-Fa-f]{8}-[0-9A-Fa-f]{8}-[0-9]+", snapshot))
        prefix += "SET TRANSACTION SNAPSHOT " + literal(snapshot) + ";\n"
    return (prefix + """SET LOCAL TIME ZONE 'UTC';
SET LOCAL search_path = pg_catalog;
SET LOCAL row_security = off;
SET LOCAL DateStyle = 'ISO, YMD';
SET LOCAL IntervalStyle = 'postgres';
SET LOCAL bytea_output = 'hex';
SET LOCAL extra_float_digits = 3;
SET LOCAL standard_conforming_strings = on;
""" + sql + "\nROLLBACK;\n").encode("utf-8")


def table_copy_sql(table):
    name = identifier(table["schema"]) + "." + identifier(table["table"])
    return ("COPY (SELECT to_jsonb(r)::text FROM ONLY " + name + " AS r "
            "ORDER BY (to_jsonb(r)::text) COLLATE \"C\") "
            "TO STDOUT WITH (FORMAT text, ENCODING 'UTF8');")


class StreamHash:
    """COPY text has exactly one LF per row, even for embedded newlines/NULLs."""
    def __init__(self):
        self.hash = hashlib.sha256()
        self.rows = 0
        self.last = None

    def write(self, chunk):
        self.hash.update(chunk)
        self.rows += chunk.count(b"\n")
        if chunk:
            self.last = chunk[-1]

    def result(self):
        require(self.last in (None, 10))
        return {"rows": self.rows, "sha256": self.hash.hexdigest()}


def open_directory(path, sticky_parent=False):
    """Walk with dirfds/O_NOFOLLOW, including every ancestor; never resolve symlinks."""
    path = Path(path)
    require(path.is_absolute() and ".." not in path.parts)
    fd = os.open("/", DIR_FLAGS)
    try:
        for part in path.parts[1:]:
            child = os.open(part, DIR_FLAGS, dir_fd=fd)
            os.close(fd)
            fd = child
            info = os.fstat(fd)
            sticky = sticky_parent and bool(info.st_mode & stat.S_ISVTX)
            require(info.st_uid in (0, os.geteuid()) and (info.st_mode & 0o022 == 0 or sticky))
        return fd
    except BaseException:
        os.close(fd)
        raise


def inode(info):
    return info.st_dev, info.st_ino


def private_directory(fd):
    info = os.fstat(fd)
    require(stat.S_ISDIR(info.st_mode) and info.st_uid == os.geteuid() and stat.S_IMODE(info.st_mode) == 0o700)
    return inode(info)


def private_file(stream):
    info = os.fstat(stream.fileno())
    require(stat.S_ISREG(info.st_mode) and info.st_uid == os.geteuid()
            and stat.S_IMODE(info.st_mode) == 0o600 and info.st_nlink == 1)
    return info


class BackupStore:
    def __init__(self, root):
        self.path = root / "storage/app/private/customer-import-backups"
        self.fd = open_directory(root)
        try:
            for part in ("storage", "app", "private", "customer-import-backups"):
                try:
                    os.mkdir(part, 0o700, dir_fd=self.fd)
                except FileExistsError:
                    pass
                child = os.open(part, DIR_FLAGS, dir_fd=self.fd)
                os.close(self.fd)
                self.fd = child
                info = os.fstat(child)
                require(info.st_uid == os.geteuid() and info.st_mode & 0o022 == 0)
            self.identity = private_directory(self.fd)
        except BaseException:
            os.close(self.fd)
            raise

    def verify(self):
        fresh = open_directory(self.path)
        try:
            require(private_directory(fresh) == self.identity == inode(os.fstat(self.fd)))
        finally:
            os.close(fresh)

    def create(self, name):
        self.verify()
        fd = os.open(safe_leaf(name), os.O_RDWR | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o600, dir_fd=self.fd)
        stream = os.fdopen(fd, "w+b", buffering=0)
        try:
            private_file(stream)
            return stream
        except BaseException:
            stream.close()
            raise

    def attest_file(self, name, stream):
        self.verify()
        info = private_file(stream)
        current = os.stat(safe_leaf(name), dir_fd=self.fd, follow_symlinks=False)
        require(stat.S_ISREG(current.st_mode) and inode(current) == inode(info) and current.st_nlink == 1)

    def save_manifest(self, name, document):
        with self.create(name) as stream:
            write_file_bytes(stream, canonical_json(document) + b"\n")
            os.fsync(stream.fileno())
            self.attest_file(name, stream)
        os.fsync(self.fd)

    def close(self):
        os.close(self.fd)


class OwnedRuntime:
    def __init__(self):
        parent = Path("/private/tmp" if sys.platform == "darwin" else "/tmp")
        self.parent_fd = open_directory(parent, sticky_parent=True)
        self.name = "cib-" + uuid.uuid4().hex[:20]
        self.path = parent / self.name
        os.mkdir(self.name, 0o700, dir_fd=self.parent_fd)
        self.fd = os.open(self.name, DIR_FLAGS, dir_fd=self.parent_fd)
        self.identity = private_directory(self.fd)
        for name in ("home", "tmp", "empty", "socket"):
            os.mkdir(name, 0o700, dir_fd=self.fd)
        self.data = self.path / "data"
        self.data_identity = None
        require(len(os.fsencode(self.path / "socket" / f".s.PGSQL.{SOCKET_PORT}")) < 104)

    def verify(self):
        require(inode(os.stat(self.name, dir_fd=self.parent_fd, follow_symlinks=False)) == self.identity)
        fresh = open_directory(self.path, sticky_parent=True)
        try:
            require(private_directory(fresh) == self.identity)
        finally:
            os.close(fresh)
        if self.data_identity is not None:
            data_fd = os.open("data", DIR_FLAGS, dir_fd=self.fd)
            try:
                require(private_directory(data_fd) == self.data_identity)
            finally:
                os.close(data_fd)

    def remember_data(self):
        fd = os.open("data", DIR_FLAGS, dir_fd=self.fd)
        try:
            self.data_identity = private_directory(fd)
        finally:
            os.close(fd)

    def remove(self):
        self.verify()
        require(shutil.rmtree.avoids_symlink_attacks)
        shutil.rmtree(self.name, dir_fd=self.parent_fd)

    def close(self):
        os.close(self.fd)
        os.close(self.parent_fd)


def clean_environment(runtime, inherited_path):
    return {
        "PATH": inherited_path, "HOME": str(runtime.path / "home"),
        "TMPDIR": str(runtime.path / "tmp"), "TMP": str(runtime.path / "tmp"), "TEMP": str(runtime.path / "tmp"),
        "LANG": "C", "LC_ALL": "C", "TZ": "UTC",
        "PGCONNECT_TIMEOUT": "5", "PGPASSFILE": str(runtime.path / "empty/no-pgpass"),
        "PGSYSCONFDIR": str(runtime.path / "empty"), "PGCLIENTENCODING": "UTF8", "PGTZ": "UTC",
        "PHP_INI_SCAN_DIR": str(runtime.path / "empty"), "XDEBUG_MODE": "off",
    }


def source_php_environment(clean, inherited):
    env = dict(clean)
    env.update({key: value for key, value in inherited.items()
                if key.startswith(("APP_", "DB_")) or key == "DATABASE_URL"})
    return env


def source_pg_environment(clean, config, milliseconds):
    # Build independently from source PHP / os.environ; never pass either to the owned cluster.
    require(config["app_env"] == "local" and config["driver"] == "pgsql" and config["database"] == "belbur_aqua_dev")
    host = config["host"]
    require(host in ("127.0.0.1", "::1") and ipaddress.ip_address(host).is_loopback)
    require(type(config["port"]) is int and 1 <= config["port"] <= 65535)
    require(isinstance(config["username"], str) and config["username"] and "\x00" not in config["username"])
    require(isinstance(config["password"], str) and "\x00" not in config["password"])
    require(config["sslmode"] in ("disable", "allow", "prefer", "require", "verify-ca", "verify-full"))
    return dict(clean, PGHOST=host, PGHOSTADDR=host, PGPORT=str(config["port"]),
                PGDATABASE="belbur_aqua_dev", PGUSER=config["username"], PGPASSWORD=config["password"],
                PGSSLMODE=config["sslmode"], PGGSSENCMODE="disable",
                PGOPTIONS=f"-c default_transaction_read_only=on -c statement_timeout={milliseconds} "
                          "-c lock_timeout=5000 -c row_security=off -c application_name=customer_import_backup")


def owned_pg_environment(clean, runtime, database="postgres", readonly=False, milliseconds=120000):
    return dict(clean, PGHOST=str(runtime.path / "socket"), PGPORT=str(SOCKET_PORT),
                PGDATABASE=database, PGUSER="postgres", PGSSLMODE="disable", PGGSSENCMODE="disable",
                PGOPTIONS=f"-c statement_timeout={milliseconds} -c lock_timeout=5000 "
                          f"-c default_transaction_read_only={'on' if readonly else 'off'} "
                          "-c application_name=customer_import_backup_owned")


@contextmanager
def deferred_signals():
    previous = signal.pthread_sigmask(signal.SIG_BLOCK, {signal.SIGINT, signal.SIGTERM, signal.SIGALRM})
    def child_reset():
        signal.pthread_sigmask(signal.SIG_SETMASK, previous)
    try:
        yield child_reset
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
def bounded_signals(seconds):
    def interrupt(signum, frame):
        if signum == signal.SIGALRM:
            raise TimeoutError()
        raise KeyboardInterrupt()
    saved = {sig: signal.signal(sig, interrupt) for sig in (signal.SIGINT, signal.SIGTERM, signal.SIGALRM)}
    signal.setitimer(signal.ITIMER_REAL, seconds)
    try:
        yield
    finally:
        signal.setitimer(signal.ITIMER_REAL, 0)
        for sig, handler in saved.items():
            signal.signal(sig, handler)


def stop_command(process):
    for sig, grace in ((signal.SIGTERM, 1), (signal.SIGKILL, 2)):
        try:
            os.killpg(process.pid, sig)
        except ProcessLookupError:
            pass
        try:
            process.wait(timeout=grace)
        except subprocess.TimeoutExpired:
            pass
    require(process.poll() is not None)
    for pipe in (process.stdin, process.stdout, process.stderr):
        if pipe is not None:
            pipe.close()


class Commands:
    def __init__(self, root, deadline):
        self.root, self.deadline = root, deadline
        self.children = set()
        self.watched = set()
        self.cleanup_uncertain = False

    def remaining(self, seconds):
        remaining = min(seconds, self.deadline - time.monotonic())
        if remaining <= 0:
            raise TimeoutError()
        return remaining

    def check(self):
        self.remaining(1)
        require(all(child.poll() is None for child in self.watched))

    def spawn(self, args, env, stdin=subprocess.PIPE):
        self.check()
        with deferred_signals() as reset:
            child = subprocess.Popen([str(arg) for arg in args], cwd=self.root, env=env, stdin=stdin,
                                     stdout=subprocess.PIPE, stderr=subprocess.DEVNULL,
                                     start_new_session=True, bufsize=0, preexec_fn=reset)
            self.children.add(child)
        return child

    def reap(self, process):
        self.watched.discard(process)
        try:
            stop_command(process)
        except BaseException:
            self.cleanup_uncertain = True
            raise
        else:
            self.children.discard(process)

    def run(self, args, env, seconds, data=b"", sink=None, input_file=None, check=True):
        process = None
        result = bytearray()
        end = time.monotonic() + self.remaining(seconds)
        try:
            process = self.spawn(args, env, stdin=input_file if input_file is not None else subprocess.PIPE)
            pending = memoryview(data)
            exited_at = None
            with selectors.DefaultSelector() as selector:
                os.set_blocking(process.stdout.fileno(), False)
                selector.register(process.stdout, selectors.EVENT_READ, "out")
                if input_file is None:
                    if pending:
                        os.set_blocking(process.stdin.fileno(), False)
                        selector.register(process.stdin, selectors.EVENT_WRITE, "in")
                    else:
                        process.stdin.close()
                while selector.get_map() or process.poll() is None:
                    self.check()
                    if time.monotonic() >= end:
                        raise TimeoutError()
                    if process.poll() is not None:
                        if exited_at is None:
                            exited_at = time.monotonic()
                        require(time.monotonic() - exited_at < 1)
                    for key, _ in selector.select(min(0.1, max(0, end - time.monotonic()))):
                        try:
                            if key.data == "in":
                                written = os.write(key.fd, pending[:65536])
                                require(written > 0)
                                pending = pending[written:]
                                if not pending:
                                    selector.unregister(key.fileobj)
                                    process.stdin.close()
                            else:
                                chunk = os.read(key.fd, 65536)
                                if not chunk:
                                    selector.unregister(key.fileobj)
                                elif sink is not None:
                                    sink.write(chunk)
                                else:
                                    require(len(result) + len(chunk) <= MAX_CAPTURE)
                                    result.extend(chunk)
                        except (BlockingIOError, InterruptedError):
                            continue
            status = process.wait(timeout=self.remaining(1))
            if check and status:
                raise CommandFailed()
            return status, bytes(result)
        finally:
            if process is not None:
                self.reap(process)

    def close(self):
        for child in tuple(self.children):
            try:
                self.reap(child)
            except BaseException:
                self.cleanup_uncertain = True
        require(not self.children and not self.cleanup_uncertain)


class PrivateHelper:
    def __init__(self, commands, php_args, environment, request):
        self.commands = commands
        self.child = commands.spawn(php_args + [str(HELPER)], environment)
        self.buffer = bytearray()
        self.send(request)

    def send(self, request):
        pending = memoryview(canonical_json(dict(request, protocol=PROTOCOL)) + b"\n")
        end = time.monotonic() + self.commands.remaining(5)
        os.set_blocking(self.child.stdin.fileno(), False)
        with selectors.DefaultSelector() as selector:
            selector.register(self.child.stdin, selectors.EVENT_WRITE)
            while pending:
                self.commands.check()
                if time.monotonic() >= end:
                    raise TimeoutError()
                if selector.select(0.1):
                    try:
                        written = os.write(self.child.stdin.fileno(), pending)
                        require(written > 0)
                        pending = pending[written:]
                    except (BlockingIOError, InterruptedError):
                        continue

    def receive(self, seconds=30):
        end = time.monotonic() + self.commands.remaining(seconds)
        os.set_blocking(self.child.stdout.fileno(), False)
        with selectors.DefaultSelector() as selector:
            selector.register(self.child.stdout, selectors.EVENT_READ)
            while b"\n" not in self.buffer:
                self.commands.check()
                if time.monotonic() >= end:
                    raise TimeoutError()
                if selector.select(0.1):
                    try:
                        chunk = os.read(self.child.stdout.fileno(), 65536)
                    except (BlockingIOError, InterruptedError):
                        continue
                    require(chunk and len(self.buffer) + len(chunk) <= MAX_CAPTURE)
                    self.buffer.extend(chunk)
        line, _, remainder = self.buffer.partition(b"\n")
        self.buffer = bytearray(remainder)
        response = json.loads(line)
        require(isinstance(response, dict) and response.get("ok") is True)
        return response

    def finish(self):
        self.commands.watched.discard(self.child)
        self.send({"action": "finish"})
        require(self.receive(5) == {"ok": True, "closed": True})
        require(self.child.wait(timeout=self.commands.remaining(5)) == 0 and not self.buffer)
        self.commands.reap(self.child)


def discover(commands, clean, inherited):
    path = inherited.get("PATH", os.defpath)
    php = shutil.which("php", path=path)
    require(php is not None)
    explicit = inherited.get("PG_BINDIR")
    if explicit:
        directories = [Path(explicit).expanduser().resolve()]
    else:
        initdb = shutil.which("initdb", path=path)
        directories = [Path(initdb).resolve().parent] if initdb else []
        config = shutil.which("pg_config", path=path)
        if config and not any(all((directory / name).is_file() for name in PG_PROGRAMS) for directory in directories):
            _, output = commands.run([config, "--bindir"], clean, 5)
            directories.append(Path(output.decode("utf-8").strip()))
    for directory in directories:
        if directory.is_absolute() and all((directory / name).is_file() and os.access(directory / name, os.X_OK)
                                           for name in PG_PROGRAMS):
            return Path(php).absolute(), {name: directory / name for name in PG_PROGRAMS}
    raise SafetyError()


def php_arguments(commands, php, clean):
    args = [str(php), "-n", "-d", "display_errors=0", "-d", "display_startup_errors=0", "-d", "log_errors=0",
            "-d", "auto_prepend_file=", "-d", "auto_append_file=", "-d", "variables_order=EGPCS",
            "-d", "opcache.enable_cli=0", "-d", "memory_limit=256M"]
    helper = PrivateHelper(commands, args, clean, {"action": "probe"})
    try:
        info = helper.receive(10)
        require(helper.child.wait(timeout=commands.remaining(5)) == 0)
    finally:
        commands.reap(helper.child)
    loaded = {name.lower() for name in info["extensions"]}
    directory = Path(info["extension_dir"])
    require(directory.is_absolute())
    for name in PHP_EXTENSIONS:
        if name.lower() not in loaded:
            extension = directory / (name.lower() + ".so")
            require(extension.is_file())
            args += ["-d", "extension=" + str(extension)]
    return args


def psql_arguments(pg):
    return [pg["psql"], "-X", "--no-password", "--quiet", "--no-align", "--tuples-only",
            "--set=ON_ERROR_STOP=1", "--pset=pager=off", "--file=-"]


def psql_json(commands, pg, env, sql, seconds, snapshot=None):
    _, output = commands.run(psql_arguments(pg), env, seconds, data=read_transaction(sql, snapshot))
    return json.loads(output)


def stream_digest(commands, pg, env, sql, seconds, snapshot=None):
    digest = StreamHash()
    commands.run(psql_arguments(pg), env, seconds, data=read_transaction(sql, snapshot), sink=digest)
    return digest.result()


def write_file_bytes(stream, data):
    pending = memoryview(data)
    while pending:
        written = stream.write(pending)
        require(written is not None and written > 0)
        pending = pending[written:]


class DumpWriter:
    def __init__(self, stream):
        self.stream = stream

    def write(self, chunk):
        write_file_bytes(self.stream, chunk)


def archive_digest(stream, commands):
    private_file(stream)
    stream.seek(0)
    require(stream.read(5) == b"PGDMP")
    stream.seek(0)
    digest, size = hashlib.sha256(), 0
    while True:
        commands.check()
        chunk = stream.read(1024 * 1024)
        if not chunk:
            break
        size += len(chunk)
        digest.update(chunk)
    require(size > 5 and size == private_file(stream).st_size)
    stream.seek(0)
    return {"bytes": size, "sha256": digest.hexdigest()}


def database_sql(database):
    require(database["encoding"] == "UTF8")
    provider = {"c": "libc", "i": "icu", "b": "builtin"}.get(database["locale_provider"])
    require(provider is not None)
    sql = ("CREATE DATABASE " + identifier(TARGET_DB) + " WITH TEMPLATE template0 OWNER "
           + identifier(database["owner"]) + " ENCODING 'UTF8' LOCALE_PROVIDER " + provider
           + " LC_COLLATE " + literal(database["collate"]) + " LC_CTYPE " + literal(database["ctype"]))
    if provider != "libc":
        sql += (" ICU_LOCALE " if provider == "icu" else " BUILTIN_LOCALE ") + literal(database["locale"])
    return sql + ";\n"


def owned_guard_sql(runtime, system_identifier):
    require(re.fullmatch(r"[0-9]+", system_identifier) is not None)
    return ("DO $backup_guard$ BEGIN IF current_setting('data_directory') <> " + literal(str(runtime.data))
            + " OR inet_server_addr() IS NOT NULL OR current_setting('listen_addresses') <> ''"
            + " OR (SELECT system_identifier::text FROM pg_control_system()) <> " + literal(system_identifier)
            + " THEN RAISE EXCEPTION 'owned identity'; END IF; END $backup_guard$;\n")


class Cluster:
    def __init__(self, runtime, commands, pg, clean, version):
        self.runtime, self.commands, self.pg, self.clean, self.version = runtime, commands, pg, clean, version
        self.child = None
        self.init_started = False
        self.initialized = False
        self.system_identifier = None

    def control(self, commands):
        self.runtime.verify()
        _, output = commands.run([self.pg["pg_controldata"], "-D", self.runtime.data], self.clean, 5)
        info = dict(line.split(":", 1) for line in output.decode("ascii").splitlines() if ":" in line)
        state = info.get("Database cluster state", "").strip()
        system_identifier = info.get("Database system identifier", "").strip()
        require(re.fullmatch(r"[0-9]+", system_identifier) is not None)
        if self.system_identifier is not None:
            require(system_identifier == self.system_identifier)
        return state, system_identifier

    def start(self):
        self.runtime.verify()
        self.init_started = True
        self.commands.run([self.pg["initdb"], "-D", self.runtime.data, "-U", "postgres", "--auth-local=trust",
                           "--auth-host=reject", "--encoding=UTF8", "--locale=C", "--no-instructions"], self.clean, 60)
        self.runtime.remember_data()
        self.initialized = True
        state, self.system_identifier = self.control(self.commands)
        require(state == "shut down")
        args = [self.pg["postgres"], "-D", self.runtime.data, "-c", "listen_addresses=",
                "-c", f"port={SOCKET_PORT}", "-c", "unix_socket_directories=" + str(self.runtime.path / "socket"),
                "-c", "unix_socket_permissions=0700", "-c", "ssl=off", "-c", "logging_collector=off",
                "-c", "log_destination=stderr", "-c", "log_min_messages=panic", "-c", "log_min_error_statement=panic",
                "-c", "log_statement=none", "-c", "shared_preload_libraries=", "-c", "session_preload_libraries=",
                "-c", "local_preload_libraries=", "-c", "fsync=on", "-c", "synchronous_commit=on"]
        with deferred_signals() as reset:
            self.child = subprocess.Popen([str(arg) for arg in args], cwd=self.runtime.path, env=self.clean,
                                          stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
                                          start_new_session=True, preexec_fn=reset)
            self.commands.watched.add(self.child)
        end = time.monotonic() + self.commands.remaining(30)
        env = owned_pg_environment(self.clean, self.runtime, readonly=True)
        while True:
            status, _ = self.commands.run(psql_arguments(self.pg), env, 6, data=read_transaction("SELECT 1;"), check=False)
            if status == 0:
                self.verify()
                return
            if time.monotonic() >= end:
                raise TimeoutError()
            time.sleep(0.1)

    def verify(self, database="postgres"):
        self.runtime.verify()
        require(self.child is not None and self.child.poll() is None)
        pid_path = self.runtime.data / "postmaster.pid"
        fd = os.open(pid_path, os.O_RDONLY | os.O_NOFOLLOW)
        with os.fdopen(fd, "r", encoding="utf-8") as stream:
            lines = stream.read(8192).splitlines()
        require(len(lines) >= 2 and lines[0] == str(self.child.pid) and lines[1] == str(self.runtime.data))
        env = owned_pg_environment(self.clean, self.runtime, database, readonly=True)
        identity = psql_json(self.commands, self.pg, env, IDENTITY_SQL, 10)
        require(identity["database"] == database and identity["data_directory"] == str(self.runtime.data)
                and identity["system_identifier"] == self.system_identifier
                and identity["server_version_num"] == self.version
                and identity["server_address"] is None and identity["server_port"] is None
                and identity["listen_addresses"] == "" and identity["socket_directories"] == str(self.runtime.path / "socket")
                and identity["session_user"] == "postgres" and identity["current_user"] == "postgres"
                and identity["in_recovery"] is False and identity["transaction_read_only"] == "on")
        return identity

    def prepare_database(self, roles, database):
        require(isinstance(roles, list) and len(roles) == len(set(roles)))
        self.verify()
        sql = owned_guard_sql(self.runtime, self.system_identifier)
        for role in roles:
            identifier(role)
            require(not role.startswith("pg_"))
            if role != "postgres":
                sql += "CREATE ROLE " + identifier(role) + " NOLOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS;\n"
        env = owned_pg_environment(self.clean, self.runtime)
        self.commands.run(psql_arguments(self.pg), env, 30, data=sql.encode("utf-8"))
        self.verify()  # Recheck immediately before CREATE DATABASE, not only before role creation.
        sql = owned_guard_sql(self.runtime, self.system_identifier) + database_sql(database)
        self.commands.run(psql_arguments(self.pg), env, 30, data=sql.encode("utf-8"))
        self.verify(TARGET_DB)

    def shutdown(self):
        if not self.init_started:
            return
        require(self.initialized)
        self.runtime.verify()
        if self.child is not None:
            self.commands.watched.discard(self.child)
            if self.child.poll() is None:
                self.child.send_signal(signal.SIGINT)  # PostgreSQL fast, clean shutdown; never group-kill a server.
            require(self.child.wait(timeout=12) == 0)
        require(not os.path.lexists(self.runtime.data / "postmaster.pid"))
        cleanup = Commands(ROOT, time.monotonic() + 8)
        try:
            state, _ = self.control(cleanup)
            require(state == "shut down")
        finally:
            cleanup.close()


def validate_source(response):
    require(set(response) == {"ok", "config", "identity", "database", "tables", "roles", "snapshot"})
    config, identity = response["config"], response["identity"]
    require(identity["database"] == "belbur_aqua_dev" and identity["session_user"] == config["username"]
            and identity["current_user"] == config["username"] and identity["server_address"] == config["host"]
            and identity["server_port"] == config["port"] and identity["in_recovery"] is False
            and identity["encoding"] == "UTF8" and identity["transaction_read_only"] == "on"
            and identity["transaction_isolation"] == "repeatable read"
            and type(identity["server_version_num"]) is int and identity["server_version_num"] // 10000 == 18
            and isinstance(identity["data_directory"], str) and identity["data_directory"].startswith("/")
            and re.fullmatch(r"[0-9]+", identity["system_identifier"]) is not None)
    validated_tables(response["tables"])
    read_transaction("SELECT 1;", response["snapshot"])
    return decode_app_key(config["app_key"])


def run_backup(timeout, statement_seconds, inherited):
    runtime = commands = store = helper = cluster = dump = None
    source_env = None
    stage, succeeded, cleanup_ok = "preflight", False, True
    payload = key = dump_name = manifest_name = None
    try:
        require(sys.version_info >= (3, 11) and os.geteuid() != 0)
        resource.setrlimit(resource.RLIMIT_CORE, (0, 0))
        fd = open_directory(ROOT)
        os.close(fd)
        require(HELPER.is_file() and not HELPER.is_symlink() and (ROOT / "vendor/autoload.php").is_file())
        stage = "private runtime allocation"
        with deferred_signals():
            runtime = OwnedRuntime()
        clean = clean_environment(runtime, inherited.get("PATH", os.defpath))
        commands = Commands(ROOT, time.monotonic() + timeout)
        stage = "binary discovery"
        php, pg = discover(commands, clean, inherited)
        stage = "private PHP configuration"
        php_args = php_arguments(commands, php, clean)
        stage = "local configuration and read-only PDO snapshot"
        helper = PrivateHelper(commands, php_args, source_php_environment(clean, inherited), {
            "action": "snapshot", "timeout_seconds": timeout, "statement_timeout_ms": statement_seconds * 1000,
        })
        response = helper.receive(min(statement_seconds + 10, 120))
        key = validate_source(response)
        require(helper.child.poll() is None)
        commands.watched.add(helper.child)
        snapshot_started = utc_now()
        version = response["identity"]["server_version_num"]
        stage = "exact PostgreSQL binary versions"
        for name in PG_PROGRAMS:
            _, output = commands.run([pg[name], "--version"], clean, 5)
            require(pg_version(output) == version)
        source_env = source_pg_environment(clean, response["config"], statement_seconds * 1000)
        stage = "independent source PostgreSQL identity"
        actual = psql_json(commands, pg, source_env, IDENTITY_SQL, 15, response["snapshot"])
        require(actual == response["identity"])
        stage = "private exclusive backup allocation"
        store = BackupStore(ROOT)
        stem = datetime.now(timezone.utc).strftime("%Y%m%dT%H%M%S%fZ") + "-" + uuid.uuid4().hex
        dump_name, manifest_name = stem + ".dump", stem + ".manifest.json"
        dump = store.create(dump_name)
        print("Backup archive (retained even on failure): " + str(store.path / dump_name), flush=True)
        stage = "snapshot custom-format dump"
        commands.run([pg["pg_dump"], "--format=custom", "--no-password", "--file=-", "--lock-wait-timeout=5000",
                      "--snapshot=" + response["snapshot"]], source_env, statement_seconds, sink=DumpWriter(dump))
        os.fsync(dump.fileno())
        store.attest_file(dump_name, dump)
        archive = archive_digest(dump, commands)
        stage = "source snapshot streaming table hashes"
        source_tables = []
        for table in response["tables"]:
            digest = stream_digest(commands, pg, source_env, table_copy_sql(table), statement_seconds, response["snapshot"])
            source_tables.append(dict(table, **digest))
        stage = "source snapshot constraint and trigger fingerprint"
        schema_digest = stream_digest(commands, pg, source_env, SCHEMA_COPY_SQL, statement_seconds, response["snapshot"])
        stage = "release source read-only snapshot"
        helper.finish()
        helper = None
        source_env.clear()
        source_env = None
        response["config"].pop("password", None)
        response["config"].pop("app_key", None)
        stage = "initialize Unix-socket-only owned cluster"
        cluster = Cluster(runtime, commands, pg, clean, version)
        cluster.start()
        require(cluster.system_identifier != response["identity"]["system_identifier"])
        stage = "guarded isolated database creation"
        cluster.prepare_database(response["roles"], response["database"])
        stage = "guarded full archive restore"
        cluster.verify(TARGET_DB)  # Fail closed immediately before pg_restore, never use source connection settings.
        store.attest_file(dump_name, dump)
        require(archive_digest(dump, commands) == archive)
        restore_env = owned_pg_environment(clean, runtime, TARGET_DB, milliseconds=statement_seconds * 1000)
        commands.run([pg["pg_restore"], "--no-password", "--exit-on-error", "--single-transaction", "--dbname=" + TARGET_DB],
                     restore_env, statement_seconds, input_file=dump)
        stage = "restored table inventory"
        restored_identity = cluster.verify(TARGET_DB)
        readonly = owned_pg_environment(clean, runtime, TARGET_DB, readonly=True, milliseconds=statement_seconds * 1000)
        target_tables = validated_tables(psql_json(commands, pg, readonly, TABLES_SQL, statement_seconds))
        require(target_tables == response["tables"])
        stage = "restored streaming table hashes"
        for expected in source_tables:
            digest = stream_digest(commands, pg, readonly, table_copy_sql(expected), statement_seconds)
            require(digest == {"rows": expected["rows"], "sha256": expected["sha256"]})
            name = json.dumps([expected["schema"], expected["table"]], ensure_ascii=True)
            print(f"Verified table {name}: count={digest['rows']} sha256={digest['sha256']}", flush=True)
        stage = "restored constraint and trigger fingerprint"
        require(stream_digest(commands, pg, readonly, SCHEMA_COPY_SQL, statement_seconds) == schema_digest)
        store.attest_file(dump_name, dump)
        require(archive_digest(dump, commands) == archive)
        payload = {
            "format": "customer-import-backup/v1", "app_env": "local", "source_database": "belbur_aqua_dev",
            "configuration_cached": response["config"]["configuration_cached"],
            "source_snapshot_exported_utc": snapshot_started, "target_identity": response["identity"],
            "archive": dict(archive, filename=dump_name, format="pg_dump-custom"),
            "table_hash_format": "postgres-jsonb-copy-text-v1/ONLY/UTF8/UTC/C",
            "tables": source_tables, "constraints_triggers": schema_digest,
            "restore": {"passed": True, "passed_utc": utc_now(), "identity": restored_identity,
                        "full_archive": True, "ownership_and_acl_restored": True,
                        "existing_table_triggers_disabled": False},
        }
        succeeded = True
    except BaseException as error:
        print(f"FAILED [{stage}]: {type(error).__name__}", file=sys.stderr, flush=True)
        raise
    finally:
        # Cleanup has its own finite budget; source errors/SQL/credentials are never printed.
        with cleanup_signals():
            if source_env is not None:
                source_env.clear()
            if commands is not None:
                try:
                    commands.close()  # Includes the private helper: pipe close/disconnect releases source snapshot.
                except BaseException as error:
                    cleanup_ok = False
                    print(f"FAILED [owned command cleanup]: {type(error).__name__}", file=sys.stderr, flush=True)
            if cluster is not None:
                try:
                    cluster.shutdown()
                except BaseException as error:
                    cleanup_ok = False
                    print(f"FAILED [owned clean shutdown]: {type(error).__name__}", file=sys.stderr, flush=True)
            if dump is not None:
                dump.close()
            if runtime is not None:
                if cleanup_ok:
                    try:
                        runtime.remove()
                    except BaseException as error:
                        cleanup_ok = False
                        print(f"FAILED [owned directory cleanup]: {type(error).__name__}", file=sys.stderr, flush=True)
                if not cleanup_ok:
                    print("RETAINED owned runtime (shutdown/ownership uncertain): " + str(runtime.path), file=sys.stderr, flush=True)
                runtime.close()
            if not succeeded or not cleanup_ok:
                if store is not None:
                    store.close()
    require(succeeded)
    if not cleanup_ok:
        raise CleanupUnconfirmed()
    try:
        # Publish a success attestation only AFTER all comparisons and confirmed clean shutdown.
        payload["restore"]["clean_shutdown_confirmed"] = True
        payload["completed_utc"] = utc_now()
        store.save_manifest(manifest_name, signed_manifest(payload, key))
        print("Verified backup manifest: " + str(store.path / manifest_name), flush=True)
        print("PASS: backup, all table hashes, full restore and clean shutdown verified; parent may review before migrations.", flush=True)
    finally:
        store.close()
    return 0


def bounded_integer(value):
    try:
        number = int(value)
    except (ValueError, TypeError):
        raise argparse.ArgumentTypeError("expected seconds in 1..86400") from None
    if not 1 <= number <= 86400:
        raise argparse.ArgumentTypeError("expected seconds in 1..86400")
    return number


class PrivateArgumentParser(argparse.ArgumentParser):
    def error(self, message):
        # argparse normally echoes unknown argument contents, which may contain credentials.
        self.print_usage(sys.stderr)
        self.exit(2, "Invalid invocation; use --help. Argument contents are not echoed.\n")


def main(argv=None):
    parser = PrivateArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("--approve-local-a2b", action="store_true", required=True,
                        help="explicitly authorize ONLY a read-only local belbur_aqua_dev backup + new isolated restore")
    parser.add_argument("--timeout", type=bounded_integer, default=900, help="total work budget in seconds; cleanup adds bounded grace")
    parser.add_argument("--statement-timeout", type=bounded_integer, default=300, help="per-command/query upper bound in seconds")
    args = parser.parse_args(argv)
    previous_umask = os.umask(0o077)
    try:
        with bounded_signals(args.timeout):
            return run_backup(args.timeout, min(args.statement_timeout, args.timeout), dict(os.environ))
    except KeyboardInterrupt:
        print("STOPPED [interruption]; no migration is authorized.", file=sys.stderr)
        return 130
    except TimeoutError:
        print("STOPPED [bounded timeout]; no migration is authorized.", file=sys.stderr)
        return 124
    except BaseException as error:
        print(f"STOPPED [backup verification]: {type(error).__name__}; no migration is authorized.", file=sys.stderr)
        return 1
    finally:
        os.umask(previous_umask)


if __name__ == "__main__":
    sys.exit(main())
