"""No-DB tests: python3 -B -m unittest discover -s tests/Support -p test_isolated_postgres.py."""

import argparse
from contextlib import ExitStack, contextmanager
import io
import json
import os
from pathlib import Path
import pty
import select
import signal
import subprocess
import sys
import time
import tty
import unittest
from unittest import mock

sys.dont_write_bytecode = True
import isolated_postgres as runner


class FixtureTest(unittest.TestCase):
    def setUp(self):
        self.temporary = runner.OwnedDirectory(runner.ROOT)
        self.addCleanup(self.temporary.close)
        self.root = self.temporary.path / "checkout"
        for relative in ("app", "bootstrap/cache", "config", "database", "resources", "routes", "tests/Unit",
                         "tests/Feature", "public/build", "vendor/bin", "vendor/pestphp/pest/.temp",
                         "storage/framework/testing"):
            (self.root / relative).mkdir(parents=True, exist_ok=True)
        for relative in ("bootstrap/app.php", "bootstrap/providers.php", "tests/Unit/ExampleTest.php",
                         "tests/Feature/ExampleTest.php", "vendor/autoload.php", "vendor/bin/pest",
                         "composer.json", "composer.lock", "phpunit.xml", "public/build/manifest.json"):
            (self.root / relative).write_text("fixture\n")
        self.output = io.StringIO()
        self.stdout = mock.patch("sys.stdout", self.output)
        self.stderr = mock.patch("sys.stderr", self.output)
        self.stdout.start()
        self.stderr.start()
        self.addCleanup(self.stdout.stop)
        self.addCleanup(self.stderr.stop)

    def owned(self):
        owned = runner.OwnedDirectory(self.root)
        self.addCleanup(owned.close)
        return owned


class EnvironmentTests(FixtureTest):
    def test_environment_does_not_inherit_credentials_ini_or_observers(self):
        with mock.patch.dict(os.environ, {
            "DB_PASSWORD": "deployment", "DB_URL": "postgres://deployment", "PGSERVICE": "production",
            "APP_KEY": "deployment", "SENTRY_DSN": "external", "AWS_SECRET_ACCESS_KEY": "deployment",
            "PHPRC": "/user/php.ini", "PHP_INI_SCAN_DIR": "/herd", "LD_PRELOAD": "/agent.so",
        }, clear=True):
            env = runner.isolated_environment(self.root, 45678, "/safe/bin")
        self.assertEqual(env["DB_PASSWORD"], "")
        self.assertEqual(env["DB_URL"], "")
        self.assertEqual(env["APP_ENV"], "testing")
        self.assertEqual(env["DB_HOST"], "127.0.0.1")
        self.assertEqual(env["DB_PORT"], "45678")
        self.assertEqual(env["DB_DATABASE"], "belbur_aqua_test")
        self.assertEqual(env["DB_USERNAME"], "postgres")
        self.assertEqual(env["BCRYPT_ROUNDS"], "4")
        for key in ("PGSERVICE", "SENTRY_DSN", "AWS_SECRET_ACCESS_KEY", "LD_PRELOAD"):
            self.assertNotIn(key, env)
        for key in ("HOME", "TMPDIR", "APP_CONFIG_CACHE", "APP_PACKAGES_CACHE", "APP_SERVICES_CACHE",
                    "APP_EVENTS_CACHE", "APP_ROUTES_CACHE", "VIEW_COMPILED_PATH", "LARAVEL_STORAGE_PATH",
                    "PHPRC", "PHP_INI_SCAN_DIR", "PGPASSFILE", "PGSYSCONFDIR"):
            self.assertTrue(Path(env[key]).is_relative_to(self.root), key)
        for key in ("PULSE_ENABLED", "TELESCOPE_ENABLED", "NIGHTWATCH_ENABLED"):
            self.assertEqual(env[key], "false")
        for key in ("CACHE_STORE", "MAIL_MAILER", "SESSION_DRIVER"):
            self.assertEqual(env[key], "array")
        self.assertEqual(env["QUEUE_CONNECTION"], "sync")

    def test_checkout_creates_private_empty_env_without_copying_user_state(self):
        owned = self.owned()
        original_env = self.root / ".env"
        original_env.write_text("must not be copied")
        (self.root / "config/site.env").write_text("must not be copied")
        (self.root / "bootstrap/cache/config.php").write_text("must not be copied")
        (self.root / "vendor/pestphp/pest/.temp/only.lock").write_text("must not narrow this run")
        (self.root / "storage/customer-upload").write_text("must not be copied")
        (self.root / "public/storage").symlink_to(self.root / "storage", target_is_directory=True)
        project = runner.prepare_checkout(self.root, owned.path)
        isolated_env = project / ".env"
        self.assertTrue(isolated_env.is_file())
        self.assertFalse(isolated_env.is_symlink())
        self.assertEqual(isolated_env.read_bytes(), b"")
        self.assertEqual(isolated_env.stat().st_mode & 0o777, 0o600)
        self.assertNotEqual(isolated_env.stat().st_ino, original_env.stat().st_ino)
        self.assertEqual(original_env.read_text(), "must not be copied")
        for relative in (".env.testing", "site.env", "config/site.env", "bootstrap/cache/config.php", "public/storage",
                         "storage/customer-upload", "vendor/pestphp/pest/.temp/only.lock"):
            self.assertFalse((project / relative).exists(), relative)
        self.assertEqual((project / "phpunit.xml").read_bytes(), (self.root / "phpunit.xml").read_bytes())
        self.assertTrue((project / "storage/framework/testing").is_dir())
        self.assertFalse((project / "vendor").is_symlink())
        (project / "tests/Unit/ExampleTest.php").write_text("private change")
        self.assertEqual((self.root / "tests/Unit/ExampleTest.php").read_text(), "fixture\n")
        self.assertTrue((self.root / "vendor/pestphp/pest/.temp/only.lock").exists())

    def test_php_configuration_and_worker_launcher_never_import_user_ini(self):
        owned = self.owned()
        processes = mock.Mock()
        processes.run.return_value = (0, json.dumps({"extensions": runner.PHP_EXTENSIONS, "extension_dir": "/unused"}))
        env = runner.isolated_environment(owned.path, 45678, "/safe/bin")
        args = runner.configure_php(processes, Path("/safe/php"), owned.path, env)
        self.assertEqual(processes.run.call_args.args[1][1:3], ["-n", "-r"])
        self.assertEqual(args, ["/safe/php", "-c", str(owned.path / "php.ini")])
        config = (owned.path / "php.ini").read_text()
        self.assertIn("isolated-bootstrap.php", config)
        self.assertIn("opcache.enable_cli=", config)
        self.assertNotIn("herd", config.lower())
        launcher = (owned.path / "php-worker").read_text()
        self.assertIn("/usr/bin/env -i", launcher)
        self.assertIn("PHP_INI_SCAN_DIR=", launcher)
        self.assertIn("DB_DATABASE=belbur_aqua_test", launcher)
        self.assertIn('"$@"', launcher)
        self.assertTrue(os.access(owned.path / "php-worker", os.X_OK))

    def test_missing_required_extension_is_actionable(self):
        owned = self.owned()
        processes = mock.Mock()
        processes.run.return_value = (0, json.dumps({"extensions": [], "extension_dir": str(owned.path / "missing")}))
        with self.assertRaisesRegex(runner.RunnerError, "PHP needs extension bcmath"):
            runner.configure_php(processes, Path("/safe/php"), owned.path, {})

    def test_owned_directory_creates_missing_storage_parents_but_does_not_remove_them(self):
        fresh = self.root / "fresh-checkout"
        fresh.mkdir()
        owned = runner.OwnedDirectory(fresh)
        self.addCleanup(owned.close)
        parent = fresh / "storage/framework/testing"
        self.assertEqual(owned.path.parent, parent)
        self.assertTrue(parent.is_dir())
        owned.close()
        self.assertTrue(parent.is_dir())
        self.assertEqual(list(parent.iterdir()), [])

    def test_owned_directory_creates_missing_testing_leaf_and_preserves_ancestors(self):
        parent = self.root / "storage/framework/testing"
        parent.rmdir()
        ancestor = parent.parent
        original_mode = ancestor.stat().st_mode
        sibling = ancestor / "existing-artifact"
        sibling.write_text("untouched")
        owned = self.owned()
        owned.close()
        self.assertTrue(parent.is_dir())
        self.assertEqual(ancestor.stat().st_mode, original_mode)
        self.assertEqual(sibling.read_text(), "untouched")

    def test_owned_directory_rejects_symlinked_parent_and_ancestors_before_creating_anything(self):
        for relative in ("storage", "storage/framework", "storage/framework/testing"):
            for dangling in (False, True):
                with self.subTest(relative=relative, dangling=dangling):
                    case = self.root / (relative.replace("/", "-") + str(dangling))
                    case.mkdir()
                    target = case / "external"
                    if not dangling:
                        target.mkdir()
                        (target / "existing-artifact").write_text("untouched")
                    link = case / relative
                    link.parent.mkdir(parents=True, exist_ok=True)
                    link.symlink_to(target, target_is_directory=True)
                    with self.assertRaisesRegex(runner.RunnerError, "symlinked"):
                        runner.OwnedDirectory(case)
                    if dangling:
                        self.assertFalse(target.exists())
                    else:
                        self.assertEqual([path.name for path in target.iterdir()], ["existing-artifact"])
                        self.assertEqual((target / "existing-artifact").read_text(), "untouched")

    def test_owned_cleanup_leaves_other_artifacts_alone_and_is_idempotent(self):
        sibling = self.root / "storage/framework/testing/another-report.json"
        sibling.write_text("untouched")
        owned = self.owned()
        (owned.path / "private-report.json").write_text("temporary")
        owned.close()
        owned.close()
        self.assertFalse(owned.path.exists())
        self.assertEqual(sibling.read_text(), "untouched")

    def test_owned_cleanup_refuses_a_replaced_directory(self):
        owned = self.owned()
        original = owned.path.with_name(owned.path.name + "-moved")
        owned.path.rename(original)
        owned.path.symlink_to(original, target_is_directory=True)
        with self.assertRaisesRegex(runner.RunnerError, "changed identity"):
            owned.close()
        owned.path.unlink()
        original.rename(owned.path)


class ArgumentTests(FixtureTest):
    def test_paths_filters_and_separator_are_forwarded_without_option_smuggling(self):
        self.assertEqual(runner.validate_pest_args([
            "--", "tests/Unit/ExampleTest.php", "--filter", "password|email", "--compact", "--group=security",
        ], self.root), ["tests/Unit/ExampleTest.php", "--filter=password|email", "--compact", "--group=security"])
        self.assertEqual(runner.validate_pest_args([str(self.root / "tests/Feature")], self.root), ["tests/Feature"])
        self.assertEqual(runner.validate_pest_args(["--filter=--bootstrap=evil"], self.root), ["--filter=--bootstrap=evil"])

    def test_unsafe_or_unknown_options_are_rejected(self):
        for arg in ("--bootstrap=x", "--configuration=x", "-c", "-cother.xml", "-dauto_prepend_file=x",
                    "--parallel", "--processes=2", "--browser", "--init", "--env=production",
                    "--log-junit=/shared/file", "--cache-directory=/shared", "--coverage-html=/shared",
                    "--teamcity", "--mutate", "--watch", "--test-directory=tests/Browser"):
            with self.subTest(arg=arg), self.assertRaises(runner.RunnerError):
                runner.validate_pest_args([arg], self.root)

    def test_browser_outside_missing_and_symlink_paths_are_rejected(self):
        (self.root / "tests/Unit/outside").symlink_to(self.root / "public", target_is_directory=True)
        for path in ("tests/Browser", "tests", "../outside.php", "tests/Feature/missing.php", "tests/Unit/outside"):
            with self.subTest(path=path), self.assertRaises(runner.RunnerError):
                runner.validate_pest_args([path], self.root)

    def test_missing_values_and_invalid_timeouts_are_rejected(self):
        for args in (["--filter"], ["--group="]):
            with self.assertRaises(runner.RunnerError):
                runner.validate_pest_args(args, self.root)
        for value in ("0", "-1", "nan", "1.5"):
            with self.assertRaises(argparse.ArgumentTypeError):
                runner.positive_seconds(value)
        self.assertEqual(runner.positive_seconds("300"), 300)


class ProcessTests(FixtureTest):
    def fake_process(self, status=0):
        pipes = []
        for _ in range(2):
            reader, writer = os.pipe()
            os.close(writer)
            stream = os.fdopen(reader, "rb", buffering=0)
            self.addCleanup(stream.close)
            pipes.append(stream)
        process = mock.Mock(pid=987654, returncode=status, stdout=pipes[0], stderr=pipes[1])
        process.wait.return_value = status
        process.poll.return_value = status
        return process

    @contextmanager
    def parent_outputs(self, stdout, stderr):
        inherited = {fd: os.get_inheritable(fd) for fd in (1, 2)}
        saved = {fd: os.dup(fd) for fd in (1, 2)}
        try:
            os.dup2(stdout, 1, inheritable=False)
            os.dup2(stderr, 2, inheritable=False)
            yield
        finally:
            for fd, original in saved.items():
                os.dup2(original, fd, inheritable=inherited[fd])
                os.close(original)

    @staticmethod
    def available_bytes(fd):
        result = bytearray()
        os.set_blocking(fd, False)
        while select.select([fd], [], [], 0)[0]:
            try:
                chunk = os.read(fd, 65536)
            except (BlockingIOError, OSError):
                break
            if not chunk:
                break
            result.extend(chunk)
        return bytes(result)

    def fake_cluster(self, status=0):
        supervisor = runner.Processes(self.root, {}, time.monotonic() + 60)
        supervisor.postgres = self.fake_process(status)
        supervisor.postgres.poll.return_value = None
        supervisor.pgdata = self.root / "pgdata"
        supervisor.pgdata.mkdir(exist_ok=True)
        supervisor.pglog = self.root / "postgres.log"
        supervisor.pglog.write_text("2026-10-19 [123] LOG:  database system is shut down\n")
        return supervisor

    def test_success_and_failure_reap_owned_process_groups(self):
        for status in (0, 7):
            with self.subTest(status=status):
                child = self.fake_process(status)
                supervisor = runner.Processes(self.root, {}, time.monotonic() + 60)
                with mock.patch.object(runner.subprocess, "Popen", return_value=child) as start, mock.patch.object(runner.os, "killpg") as kill:
                    if status:
                        with self.assertRaises(runner.CommandFailed) as raised:
                            supervisor.run("fake", ["fake"], 5)
                        self.assertEqual(raised.exception.status, status)
                    else:
                        self.assertEqual(supervisor.run("fake", ["fake"], 5), (0, ""))
                    self.assertTrue(start.call_args.kwargs["start_new_session"])
                    self.assertEqual(start.call_args.kwargs["stdout"], subprocess.PIPE)
                    self.assertEqual(start.call_args.kwargs["stderr"], subprocess.PIPE)
                    kill.assert_any_call(child.pid, signal.SIGTERM)
                    kill.assert_any_call(child.pid, signal.SIGKILL)
                    self.assertIsNone(supervisor.active)

    def test_real_commands_keep_non_inheritable_stdio_open(self):
        script = 'import os; os.write(1, b"stdout probe\\n"); os.write(2, b"stderr probe\\n")'
        for capture in (False, True):
            for non_inheritable in ((1,), (2,), (1, 2)):
                with self.subTest(capture=capture, non_inheritable=non_inheritable):
                    with (self.root / "stdout.log").open("w+b") as stdout, (self.root / "stderr.log").open("w+b") as stderr:
                        inherited = {fd: os.get_inheritable(fd) for fd in (1, 2)}
                        saved = {fd: os.dup(fd) for fd in (1, 2)}
                        try:
                            os.dup2(stdout.fileno(), 1, inheritable=1 not in non_inheritable)
                            os.dup2(stderr.fileno(), 2, inheritable=2 not in non_inheritable)
                            supervisor = runner.Processes(self.root, {}, time.monotonic() + 10)
                            status, output = supervisor.run(
                                "Python stdio probe", [sys.executable, "-I", "-B", "-c", script],
                                5, capture=capture, check=False,
                            )
                        finally:
                            for fd, original in saved.items():
                                os.dup2(original, fd, inheritable=inherited[fd])
                                os.close(original)
                        stdout.seek(0)
                        stderr.seek(0)
                        self.assertEqual(status, 0)
                        if capture:
                            self.assertEqual(output, "stdout probe\nstderr probe\n")
                            self.assertEqual(stdout.read(), b"")
                            self.assertEqual(stderr.read(), b"")
                        else:
                            self.assertEqual(output, "")
                            self.assertEqual(stdout.read(), b"stdout probe\n")
                            self.assertEqual(stderr.read(), b"stderr probe\n")

    def test_real_tty_and_non_tty_parents_receive_pipe_output_on_the_correct_descriptors(self):
        script = (
            "import json, os, stat; "
            "flags = [stat.S_ISFIFO(os.fstat(fd).st_mode) for fd in (1, 2)]; "
            "os.write(1, json.dumps(flags).encode() + b'\\n'); os.write(2, b'stderr-only\\n')"
        )
        for terminal in (False, True):
            for capture in (False, True):
                with self.subTest(terminal=terminal, capture=capture), ExitStack() as files:
                    if terminal:
                        out_master, out_fd = pty.openpty()
                        err_master, err_fd = pty.openpty()
                        for fd in (out_master, out_fd, err_master, err_fd):
                            files.callback(os.close, fd)
                        tty.setraw(out_fd)
                        tty.setraw(err_fd)
                    else:
                        stdout = files.enter_context((self.root / "stdout-pipe.log").open("w+b"))
                        stderr = files.enter_context((self.root / "stderr-pipe.log").open("w+b"))
                        out_fd, err_fd = stdout.fileno(), stderr.fileno()
                    with self.parent_outputs(out_fd, err_fd):
                        self.assertEqual([os.isatty(fd) for fd in (1, 2)], [terminal, terminal])
                        supervisor = runner.Processes(self.root, {}, time.monotonic() + 10)
                        status, output = supervisor.run("Pipe probe", [sys.executable, "-I", "-B", "-c", script], 5, capture=capture)
                    if terminal:
                        stdout_bytes = self.available_bytes(out_master)
                        stderr_bytes = self.available_bytes(err_master)
                    else:
                        stdout.seek(0)
                        stderr.seek(0)
                        stdout_bytes, stderr_bytes = stdout.read(), stderr.read()
                    self.assertEqual(status, 0)
                    if capture:
                        self.assertEqual(output, "[true, true]\nstderr-only\n")
                        self.assertEqual((stdout_bytes, stderr_bytes), (b"", b""))
                    else:
                        self.assertEqual(output, "")
                        self.assertEqual(stdout_bytes, b"[true, true]\n")
                        self.assertEqual(stderr_bytes, b"stderr-only\n")

    def test_large_real_stdout_and_stderr_do_not_deadlock_or_cross_channels(self):
        script = (
            "import os\n"
            "for _ in range(64):\n"
            " os.write(1, b'A' * 16384)\n"
            " os.write(2, b'B' * 16384)\n"
        )
        for capture in (False, True):
            with self.subTest(capture=capture), (self.root / "large-out.log").open("w+b") as stdout, (self.root / "large-err.log").open("w+b") as stderr:
                with self.parent_outputs(stdout.fileno(), stderr.fileno()):
                    supervisor = runner.Processes(self.root, {}, time.monotonic() + 10)
                    status, output = supervisor.run("Large pipe probe", [sys.executable, "-I", "-B", "-c", script], 5, capture=capture)
                stdout.seek(0)
                stderr.seek(0)
                self.assertEqual(status, 0)
                if capture:
                    self.assertEqual(len(output), 2 * 1024 * 1024)
                    self.assertEqual(output.count("A"), 1024 * 1024)
                    self.assertEqual(output.count("B"), 1024 * 1024)
                    self.assertEqual((stdout.read(), stderr.read()), (b"", b""))
                else:
                    self.assertEqual(stdout.read(), b"A" * (1024 * 1024))
                    self.assertEqual(stderr.read(), b"B" * (1024 * 1024))
                    self.assertEqual(output, "")

    def test_output_is_forwarded_while_the_real_child_is_still_running(self):
        ack = self.root / "stream-ack"
        script = (
            "import os, pathlib, sys, time\n"
            "os.write(1, b'live stdout\\n'); os.write(2, b'live stderr\\n')\n"
            "end = time.monotonic() + 3\n"
            "while not pathlib.Path(sys.argv[1]).exists() and time.monotonic() < end: time.sleep(0.01)\n"
            "raise SystemExit(0 if pathlib.Path(sys.argv[1]).exists() else 42)\n"
        )
        supervisor = runner.Processes(self.root, {}, time.monotonic() + 10)
        seen = {1: bytearray(), 2: bytearray()}
        original_write = os.write

        def observe_write(fd, data):
            written = original_write(fd, data)
            seen[fd].extend(data[:written])
            if b"live stdout" in seen[1] and b"live stderr" in seen[2]:
                self.assertIsNone(supervisor.active.poll())
                ack.write_text("parent received both channels before child exit")
            return written

        with (self.root / "live-out.log").open("w+b") as stdout, (self.root / "live-err.log").open("w+b") as stderr:
            with self.parent_outputs(stdout.fileno(), stderr.fileno()), mock.patch.object(runner.os, "write", side_effect=observe_write):
                status, _ = supervisor.run("Live pipe probe", [sys.executable, "-I", "-B", "-c", script, str(ack)], 5)
        self.assertEqual(status, 0)
        self.assertTrue(ack.is_file())

    def test_exited_leader_does_not_wait_for_an_orphan_writer_to_close_the_pipe(self):
        reader, writer = os.pipe()
        stream = os.fdopen(reader, "rb", buffering=0)
        self.addCleanup(stream.close)
        self.addCleanup(os.close, writer)
        child = mock.Mock(pid=987654, returncode=0, stdout=stream, stderr=None)
        child.poll.return_value = 0
        child.wait.return_value = 0
        supervisor = runner.Processes(self.root, {}, time.monotonic() + 10)
        with mock.patch.object(runner.subprocess, "Popen", return_value=child), mock.patch.object(runner.os, "killpg") as kill:
            status, output = supervisor.run("Orphan pipe probe", ["fake"], 0.2, capture=True)
        self.assertEqual((status, output), (0, ""))
        self.assertIn("not waiting for descendant EOF", self.output.getvalue())
        kill.assert_any_call(child.pid, signal.SIGKILL)

    def test_forwarding_handles_partial_writes_and_interrupted_nonblocking_writes(self):
        with mock.patch.object(runner.select, "select", return_value=([], [1], [])), mock.patch.object(runner.os, "write", side_effect=[InterruptedError(), 2, BlockingIOError(), 1, 2]) as write:
            check = mock.Mock()
            runner.write_all(1, b"hello", check)
        self.assertEqual([bytes(call.args[1]) for call in write.call_args_list], [b"hello", b"hello", b"llo", b"llo", b"lo"])
        self.assertEqual(check.call_count, 5)

    def test_forwarding_backpressure_respects_the_deadline_without_a_reader_thread(self):
        reader, writer = os.pipe()
        self.addCleanup(os.close, reader)
        self.addCleanup(os.close, writer)
        # Fill the destination, leaving its reader open but deliberately idle.
        os.set_blocking(writer, False)
        while True:
            try:
                os.write(writer, b"x" * 4096)
            except BlockingIOError:
                break
        end = time.monotonic() + 0.1

        def check():
            if time.monotonic() >= end:
                raise TimeoutError("backpressure deadline")

        with self.assertRaisesRegex(TimeoutError, "backpressure deadline"):
            runner.write_all(writer, b"blocked output", check)

    def test_timeout_reaps_active_child(self):
        child = self.fake_process()
        supervisor = runner.Processes(self.root, {}, 100)
        with mock.patch.object(runner.subprocess, "Popen", return_value=child), mock.patch.object(runner.os, "killpg") as kill, mock.patch.object(runner.time, "monotonic", side_effect=[0, 0, 6]):
            with self.assertRaises(TimeoutError):
                supervisor.run("fake", ["fake"], 5)
        kill.assert_any_call(child.pid, signal.SIGKILL)
        self.assertIsNone(supervisor.active)

    def test_interruption_reaps_active_child(self):
        for signum in (signal.SIGINT, signal.SIGTERM):
            child = self.fake_process()
            child.poll.side_effect = runner.Interrupted(signum)
            supervisor = runner.Processes(self.root, {}, time.monotonic() + 60)
            with self.subTest(signal=signum), mock.patch.object(runner.subprocess, "Popen", return_value=child), mock.patch.object(runner.os, "killpg") as kill:
                with self.assertRaises(runner.Interrupted):
                    supervisor.run("fake", ["fake"], 5)
                kill.assert_any_call(child.pid, signal.SIGKILL)
                self.assertIsNone(supervisor.active)

    def test_signal_during_spawn_is_delivered_only_after_child_is_tracked(self):
        for signum in (signal.SIGINT, signal.SIGTERM, signal.SIGALRM):
            child = self.fake_process()
            supervisor = runner.Processes(self.root, {}, time.monotonic() + 60)

            def spawn(*args, **kwargs):
                os.kill(os.getpid(), signum)
                return child

            expected = TimeoutError if signum == signal.SIGALRM else runner.Interrupted
            with self.subTest(signal=signum), mock.patch.object(runner.subprocess, "Popen", side_effect=spawn), mock.patch.object(runner.os, "killpg") as kill:
                with runner.bounded_signals(5), self.assertRaises(expected):
                    supervisor.run("fake", ["fake"], 5)
                kill.assert_any_call(child.pid, signal.SIGKILL)
                self.assertIsNone(supervisor.active)

    def test_real_executed_children_restore_original_mask_and_terminate_on_sigterm(self):
        # Exercise BOTH spawn paths with an actual Python child, never PostgreSQL.
        script = (
            "import json, os, signal; "
            "print(json.dumps(sorted(int(s) for s in signal.pthread_sigmask(signal.SIG_BLOCK, set()))), flush=True); "
            "os.kill(os.getpid(), signal.SIGTERM); raise SystemExit(99)"
        )
        for role in ("command", "postgres"):
            previous = signal.pthread_sigmask(signal.SIG_SETMASK, {signal.SIGUSR1})
            try:
                with self.subTest(role=role):
                    supervisor = runner.Processes(self.root, {}, time.monotonic() + 10)
                    args = [sys.executable, "-I", "-B", "-c", script]
                    if role == "command":
                        status, output = supervisor.run("Python signal probe", args, 5, capture=True, check=False)
                    else:
                        child_log = self.root / "python-child.log"
                        with child_log.open("wb") as log:
                            supervisor.start_postgres(args, self.root, log)
                            try:
                                status = supervisor.postgres.wait(timeout=5)
                            finally:
                                # This is an ordinary Python probe, not a database cluster.
                                runner.stop_group(supervisor.postgres)
                        output = child_log.read_text()
                    self.assertEqual(json.loads(output), [int(signal.SIGUSR1)])
                    self.assertEqual(status, -signal.SIGTERM)
            finally:
                signal.pthread_sigmask(signal.SIG_SETMASK, previous)

    def test_postgres_shutdown_is_attempted_even_if_test_child_reaping_fails(self):
        supervisor = self.fake_cluster()
        supervisor.active = self.fake_process()
        with mock.patch.object(runner, "stop_group", side_effect=subprocess.TimeoutExpired("fake", 2)), mock.patch.object(runner, "stop_postgres") as stop:
            with self.assertRaises(subprocess.TimeoutExpired):
                supervisor.close()
        stop.assert_called_once_with(supervisor.postgres, supervisor.pgdata, supervisor.pglog)

    def test_postgres_normal_shutdown_confirms_exit_and_state_without_group_kill(self):
        supervisor = self.fake_cluster()
        with mock.patch.object(runner.os, "killpg") as kill:
            supervisor.close()
        supervisor.postgres.send_signal.assert_called_once_with(signal.SIGINT)
        supervisor.postgres.kill.assert_not_called()
        kill.assert_not_called()
        self.assertIn("clean exit and shutdown state confirmed", self.output.getvalue())

    def test_postgres_forced_shutdown_is_never_reported_as_confirmed(self):
        supervisor = self.fake_cluster()
        supervisor.postgres.wait.side_effect = [subprocess.TimeoutExpired("fake postgres", 8), -signal.SIGKILL]
        with mock.patch.object(runner.os, "killpg") as kill:
            with self.assertRaisesRegex(runner.RunnerError, "SIGKILL was requested"):
                supervisor.close()
        supervisor.postgres.kill.assert_called_once()
        kill.assert_not_called()
        self.assertNotIn("shutdown state confirmed", self.output.getvalue())

    def test_unreaped_postmaster_does_not_claim_even_its_own_shutdown(self):
        supervisor = self.fake_cluster()
        supervisor.postgres.wait.side_effect = [
            subprocess.TimeoutExpired("fake postgres", 8), subprocess.TimeoutExpired("fake postgres", 2),
        ]
        with self.assertRaisesRegex(runner.RunnerError, "shutdown remains unconfirmed"):
            supervisor.close()
        supervisor.postgres.kill.assert_called_once()
        self.assertNotIn("shutdown state confirmed", self.output.getvalue())

    def test_postgres_nonzero_exit_is_never_reported_as_confirmed(self):
        for status in (1, -signal.SIGSEGV):
            supervisor = self.fake_cluster(status)
            supervisor.postgres.poll.return_value = status
            with self.subTest(status=status), self.assertRaisesRegex(runner.RunnerError, "backend shutdown is unconfirmed"):
                supervisor.close()
            supervisor.postgres.send_signal.assert_not_called()
            self.assertNotIn("shutdown state confirmed", self.output.getvalue())

    def test_postgres_exit_zero_is_insufficient_without_clean_state(self):
        supervisor = self.fake_cluster()
        pidfile = supervisor.pgdata / "postmaster.pid"
        pidfile.write_text("987654\n")
        with self.assertRaisesRegex(runner.RunnerError, "postmaster.pid remains"):
            supervisor.close()
        pidfile.unlink()
        supervisor.pglog.write_text("postmaster exited without a clean shutdown marker\n")
        with self.assertRaisesRegex(runner.RunnerError, "log marker is absent"):
            supervisor.close()

    def test_dead_postgres_prevents_starting_another_command(self):
        supervisor = runner.Processes(self.root, {}, time.monotonic() + 60)
        supervisor.postgres = self.fake_process(1)
        supervisor.postgres.poll.return_value = 1
        with mock.patch.object(runner.subprocess, "Popen") as start:
            with self.assertRaisesRegex(runner.RunnerError, "refusing further"):
                supervisor.run("fake", ["fake"], 5)
            start.assert_not_called()


class LifecycleTests(FixtureTest):
    def test_failure_timeout_and_interruptions_stop_postgres_and_remove_only_owned_dir(self):
        sibling = self.root / "storage/framework/testing/another-report.json"
        sibling.write_text("untouched")
        outcomes = [("Pest", outcome) for outcome in (
            None, runner.CommandFailed("Pest", 7), TimeoutError("test timeout"),
            runner.Interrupted(signal.SIGINT), runner.Interrupted(signal.SIGTERM),
        )] + [("Guarded migrations", runner.CommandFailed("Guarded migrations", 9))]
        for target, outcome in outcomes:
            with self.subTest(stage=target, outcome=type(outcome).__name__):
                supervisor = mock.Mock()
                supervisor.run.side_effect = lambda label, *args, **kwargs: self.result_or_raise(label, outcome, target)
                with ExitStack() as patches:
                    patches.enter_context(mock.patch.object(runner.os, "geteuid", return_value=501))
                    patches.enter_context(mock.patch.object(runner, "Processes", return_value=supervisor))
                    patches.enter_context(mock.patch.object(runner, "discover_binaries", return_value=(
                        Path("/fake/php"), {n: Path("/fake") / n for n in runner.PG_PROGRAMS},
                    )))
                    patches.enter_context(mock.patch.object(runner, "configure_php", return_value=["fake-php"]))
                    # Nested fixture checkout paths exceed the real socket limit; no socket/server is used here.
                    patches.enter_context(mock.patch.object(runner, "check_socket_path"))
                    patches.enter_context(mock.patch.object(runner, "verify_server"))
                    patches.enter_context(mock.patch.object(runner, "summarize"))
                    patches.enter_context(mock.patch.object(runner.subprocess, "Popen"))
                    if outcome is None:
                        self.assertEqual(runner.execute(self.root, [], 60, {"PATH": "/fake"}), 0)
                    else:
                        with self.assertRaises(type(outcome)):
                            runner.execute(self.root, [], 60, {"PATH": "/fake"})
                supervisor.close.assert_called_once()
                labels = [call.args[0] for call in supervisor.run.call_args_list]
                if target == "Guarded migrations":
                    self.assertNotIn("Pest", labels)
                else:
                    pest_args = next(call.args[1] for call in supervisor.run.call_args_list if call.args[0] == "Pest")
                    self.assertNotIn("--do-not-cache-result", pest_args)
                    self.assertIn("--do-not-record-test-run-history", pest_args)
                    self.assertIn("--display-all-issues", pest_args)
                    self.assertTrue(any(arg.startswith("--log-events-text=") for arg in pest_args))
                    self.assertIn("--with-telemetry", pest_args)
                    self.assertFalse(any(arg.startswith("--log-events-verbose-text=") for arg in pest_args))
                self.assertEqual(list((self.root / "storage/framework/testing").iterdir()), [sibling])
                self.assertEqual(sibling.read_text(), "untouched")

    @staticmethod
    def result_or_raise(label, outcome, target):
        if label == target and outcome is not None:
            raise outcome
        return 0, ""

    def test_uncertain_postgres_shutdown_retains_data_and_preserves_pest_status_and_diagnostics(self):
        cases = [
            (0, False, 1, "valid"),
            (0, True, 7, "valid"),
            (1, False, 0, "valid"),
            (-signal.SIGSEGV, False, 7, "valid"),
            (0, False, 7, "missing"),
            (0, False, 7, "malformed"),
        ]
        for pg_status, forced, pest_status, summary_kind in cases:
            with self.subTest(pg_status=pg_status, forced=forced, pest_status=pest_status, summary=summary_kind):
                self.output.seek(0)
                self.output.truncate()
                postgres = mock.Mock(pid=987654, returncode=pg_status)
                postgres.poll.return_value = None if pg_status == 0 else pg_status
                if forced:
                    postgres.wait.side_effect = [subprocess.TimeoutExpired("fake postgres", 8), -signal.SIGKILL]
                else:
                    postgres.wait.return_value = pg_status
                owner = []

                def fake_run(supervisor, label, args, *unused, **kwargs):
                    if label == "Initialize disposable PostgreSQL":
                        data = Path(args[2])
                        data.mkdir()
                        (data / "PG_VERSION").write_text("18\n")
                        owner.append(data.parent)
                        if forced or pg_status != 0:
                            (data / "postmaster.pid").write_text("987654\n")
                    if label == "Pest":
                        report = owner[0] / "junit.xml"
                        if summary_kind == "valid":
                            report.write_text('<testsuites><testcase assertions="12"/></testsuites>')
                        elif summary_kind == "malformed":
                            report.write_text("<broken")
                        (owner[0] / "phpunit-events.log").write_text(
                            "[00:00.001 / 00:00.001] [1024 bytes] Test Runner Triggered PHPUnit Warning (synthetic fixture warning)\n"
                        )
                        if not forced and pg_status == 0:
                            supervisor.pglog.write_text("2026-10-19 [123] LOG:  database system is shut down\n")
                        return pest_status, ""
                    return 0, ""

                with ExitStack() as patches:
                    patches.enter_context(mock.patch.object(runner.os, "geteuid", return_value=501))
                    patches.enter_context(mock.patch.object(runner.Processes, "run", autospec=True, side_effect=fake_run))
                    patches.enter_context(mock.patch.object(runner, "discover_binaries", return_value=(
                        Path("/fake/php"), {n: Path("/fake") / n for n in runner.PG_PROGRAMS},
                    )))
                    patches.enter_context(mock.patch.object(runner, "configure_php", return_value=["fake-php"]))
                    patches.enter_context(mock.patch.object(runner, "check_socket_path"))
                    patches.enter_context(mock.patch.object(runner, "verify_server"))
                    patches.enter_context(mock.patch.object(runner.subprocess, "Popen", return_value=postgres))
                    if pest_status:
                        with self.assertRaises(runner.CommandFailed) as raised:
                            runner.execute(self.root, ["--fail-on-warning"], 60, {"PATH": "/fake"})
                        self.assertEqual(raised.exception.status, pest_status)
                    else:
                        with self.assertRaisesRegex(runner.RunnerError, "directory retained"):
                            runner.execute(self.root, [], 60, {"PATH": "/fake"})
                output = self.output.getvalue()
                self.assertIn(f"Raw Pest exit status: {pest_status}", output)
                self.assertIn("synthetic fixture warning", output)
                if summary_kind == "valid":
                    self.assertIn("1 tests; 1 passed", output)
                    self.assertIn("12 assertions", output)
                else:
                    self.assertIn("JUnit diagnostics:", output)
                if forced or pg_status != 0:
                    self.assertTrue(owner[0].is_dir())
                    self.assertEqual((owner[0] / "pgdata/PG_VERSION").read_text(), "18\n")
                    self.assertTrue((owner[0] / "pgdata/postmaster.pid").is_file())
                    self.assertIn("Retained owned directory:", output)
                    self.assertIn("Independently verify/stop", output)
                    self.assertNotIn("shutdown state confirmed", output)
                else:
                    self.assertFalse(owner[0].exists())
                    self.assertLess(output.index("synthetic fixture warning"), output.index("Cleanup: owned temporary directory removed"))

    def test_migration_failure_reports_only_owned_logs_before_cleanup_and_keeps_status(self):
        original_logs = self.root / "storage/logs"
        original_logs.mkdir()
        original_sentinel = "ORIGINAL_LOG_MUST_NEVER_BE_READ"
        (original_logs / "laravel.log").write_text(original_sentinel)
        for mode in ("logs", "none", "postgres-only", "read-error", "collector-error"):
            with self.subTest(mode=mode):
                self.output.seek(0)
                self.output.truncate()
                supervisor = mock.Mock()
                owners = []

                def fake_run(label, args, *unused, **kwargs):
                    if label == "Initialize disposable PostgreSQL":
                        owners.append(Path(args[2]).parent)
                    if label == "Guarded migrations":
                        if mode not in ("none", "postgres-only"):
                            (owners[0] / "php-errors.log").write_text("PHP Fatal error: synthetic migration boot failure\n")
                            (owners[0] / "project/storage/logs/laravel.log").write_text("synthetic owned Laravel error\n")
                        if mode != "none":
                            (owners[0] / "postgres.log").write_text("synthetic owned PostgreSQL detail\n")
                        raise runner.CommandFailed("Guarded migrations", 7)
                    return 0, ""

                supervisor.run.side_effect = fake_run
                with ExitStack() as patches:
                    patches.enter_context(mock.patch.object(runner.os, "geteuid", return_value=501))
                    patches.enter_context(mock.patch.object(runner, "Processes", return_value=supervisor))
                    patches.enter_context(mock.patch.object(runner, "discover_binaries", return_value=(
                        Path("/fake/php"), {n: Path("/fake") / n for n in runner.PG_PROGRAMS},
                    )))
                    patches.enter_context(mock.patch.object(runner, "configure_php", return_value=["fake-php"]))
                    patches.enter_context(mock.patch.object(runner, "check_socket_path"))
                    patches.enter_context(mock.patch.object(runner, "verify_server"))
                    if mode == "read-error":
                        patches.enter_context(mock.patch.object(runner, "read_owned_log_tail", side_effect=PermissionError("synthetic log read denial")))
                    elif mode == "collector-error":
                        patches.enter_context(mock.patch.object(runner, "owned_failure_diagnostics", side_effect=OSError("synthetic collector read failure")))
                    with self.assertRaises(runner.CommandFailed) as raised:
                        runner.execute(self.root, [], 60, {"PATH": "/fake"})
                self.assertEqual(raised.exception.status, 7)
                output = self.output.getvalue()
                self.assertNotIn(original_sentinel, output)
                self.assertFalse(owners[0].exists())
                self.assertNotIn("Pest", [call.args[0] for call in supervisor.run.call_args_list])
                if mode == "logs":
                    for detail in ("synthetic migration boot failure", "synthetic owned Laravel error", "synthetic owned PostgreSQL detail"):
                        self.assertIn(detail, output)
                    marker = "Owned-run failure diagnostics: Guarded migrations"
                elif mode == "none":
                    marker = "PHP may have exited before logging"
                elif mode == "postgres-only":
                    marker = "No readable owned PHP/Laravel log output"
                    self.assertIn("synthetic owned PostgreSQL detail", output)
                elif mode == "read-error":
                    marker = "synthetic log read denial"
                else:
                    marker = "synthetic collector read failure"
                self.assertLess(output.index(marker), output.index("Cleanup: owned temporary directory removed"))
                supervisor.close.assert_called_once()
        self.assertEqual((original_logs / "laravel.log").read_text(), original_sentinel)

    def test_identity_mismatch_blocks_creation_and_migrations(self):
        supervisor = mock.Mock()
        supervisor.run.return_value = (0, "/another/server\n")
        supervisor.remaining.return_value = 5
        with self.assertRaisesRegex(runner.RunnerError, "data_directory mismatch"):
            runner.verify_server(supervisor, {"psql": "/fake/psql"}, self.root, 45678)
        self.assertEqual(supervisor.run.call_count, 1)
        self.assertIn("SHOW data_directory", supervisor.run.call_args.args[1])

    def test_private_socket_path_length_guard(self):
        runner.check_socket_path(Path("/short/owned"), 45678)
        with self.assertRaisesRegex(runner.RunnerError, "too long"):
            runner.check_socket_path(Path("/" + "long" * 30), 45678)

    def test_root_is_rejected_before_creating_any_directory(self):
        with mock.patch.object(runner.os, "geteuid", return_value=0), mock.patch.object(runner, "OwnedDirectory") as create:
            with self.assertRaisesRegex(runner.RunnerError, "cannot run as root"):
                runner.execute(self.root, [], 60, {})
            create.assert_not_called()

    def test_main_preserves_exit_statuses(self):
        outcomes = [(runner.CommandFailed("Pest", 7), 7), (TimeoutError("timeout"), 124),
                    (runner.Interrupted(signal.SIGINT), 130), (runner.Interrupted(signal.SIGTERM), 143)]
        for outcome, expected in outcomes:
            with self.subTest(outcome=type(outcome).__name__), mock.patch.object(runner, "execute", side_effect=outcome):
                self.assertEqual(runner.main([]), expected)

    def test_junit_summary_checks_real_execution_and_failures(self):
        report = self.root / "junit.xml"
        report.write_text('<testsuites><testsuite><testcase/><testcase><skipped/></testcase></testsuite></testsuites>')
        runner.summarize(report)
        self.assertIn("2 tests; 1 passed; 1 skipped", self.output.getvalue())
        for contents in ("<testsuites/>", '<testsuites><testcase><failure>exact failure</failure></testcase></testsuites>'):
            report.write_text(contents)
            with self.assertRaises(runner.RunnerError):
                runner.summarize(report)
        report.unlink()
        with self.assertRaisesRegex(runner.RunnerError, "without a JUnit report"):
            runner.summarize(report)


class DiagnosticTests(FixtureTest):
    def test_owned_log_diagnostics_are_bounded_and_redact_credential_fields(self):
        owned = self.owned()
        logs = owned.path / "project/storage/logs"
        logs.mkdir(parents=True)
        credentials = 'password="fixture private password" token=fixture-token Authorization=Bearer fixture-bearer APP_KEY=fixture-key\n'
        (owned.path / "php-errors.log").write_text("old diagnostic junk\n" * 100 + credentials + "PHP Fatal error: bounded synthetic failure\n")
        (logs / "laravel.log").write_text("owned Laravel detail\n")
        (logs / "other.log").write_text("EXTRA_LOG_MUST_BE_OMITTED")
        (logs / "site.env").write_text("ENV_FILE_MUST_NOT_BE_READ")
        with mock.patch.object(runner, "LOG_TAIL_BYTES", 256), mock.patch.object(runner, "LOG_TAIL_LINES", 3), mock.patch.object(runner, "LOG_MAX_FILES", 3):
            runner.owned_failure_diagnostics(owned.path, "Guarded migrations", runner.CommandFailed("migrate", 7))
        output = self.output.getvalue()
        self.assertIn("bounded synthetic failure", output)
        self.assertIn("bounded tail", output)
        self.assertIn("owned Laravel detail", output)
        self.assertIn("[REDACTED]", output)
        for forbidden in ("fixture private password", "fixture-token", "fixture-bearer", "fixture-key", "EXTRA_LOG_MUST_BE_OMITTED", "ENV_FILE_MUST_NOT_BE_READ"):
            self.assertNotIn(forbidden, output)
        self.assertLess(len(output), 2000)

    def test_owned_log_diagnostics_refuse_original_env_logs_symlinks_and_hardlinks(self):
        owned = self.owned()
        sentinel = "ORIGINAL_SECRET_MUST_NEVER_BE_READ"
        original_env = self.root / ".env"
        original_env.write_text(sentinel)
        original_logs = self.root / "storage/logs"
        original_logs.mkdir()
        (original_logs / "laravel.log").write_text(sentinel)
        (owned.path / "php-errors.log").symlink_to(original_env)
        os.link(original_env, owned.path / "postgres.log")
        (owned.path / "project/storage").mkdir(parents=True)
        (owned.path / "project/storage/logs").symlink_to(original_logs, target_is_directory=True)
        with mock.patch.object(runner.os, "scandir") as scan, mock.patch.object(runner.os, "open", wraps=os.open) as opened:
            runner.owned_failure_diagnostics(owned.path, "Guarded migrations", runner.CommandFailed("migrate", 7))
            scan.assert_not_called()
            opened.assert_not_called()
        output = self.output.getvalue()
        self.assertNotIn(sentinel, output)
        self.assertIn("symlinked", output)
        self.assertIn("multiply-linked", output)
        self.assertIn("No readable owned log output", output)
        with self.assertRaisesRegex(runner.RunnerError, "allowlist"):
            runner.read_owned_log_tail(owned.path, original_env)

    def test_issue_event_log_prints_multiline_warnings_and_runner_deprecations_not_normal_events(self):
        events = self.root / "events.log"
        prefix = "[00:00.001 / 00:00.001] [1024 bytes] "
        events.write_text(
            prefix + "Test Prepared (WarningNamedTest)\n"
            + prefix + "Test Triggered PHP Warning (ExampleTest, suppressed using operator) in fixture.php:73\n"
            + "                                             exact multiline warning details\n"
            + "                                             another warning detail\n"
            + prefix + "Test Passed (ExampleTest)\n"
            + prefix + "Test Runner Triggered PHPUnit Deprecation (synthetic deprecation)\n"
            + prefix + "Test Runner Triggered Warning () in fixture.php:7\n"
            + "                                             runner-level warning message\n"
        )
        runner.print_issue_events(events)
        output = self.output.getvalue()
        for detail in ("fixture.php:73", "suppressed using operator", "exact multiline warning details",
                       "another warning detail", "synthetic deprecation", "runner-level warning message"):
            self.assertIn(detail, output)
        self.assertIn("PHPUnit issue events: 3", output)
        self.assertNotIn("Test Prepared", output)
        self.assertNotIn("Test Passed", output)

    def test_nonzero_pest_gets_junit_and_issue_diagnostics_even_when_all_cases_pass(self):
        report = self.root / "junit.xml"
        report.write_text('<testsuites><testcase assertions="12"/><testcase><skipped/></testcase></testsuites>')
        events = self.root / "events.log"
        events.write_text("[00:00.001 / 00:00.001] [1024 bytes] Test Runner Triggered PHPUnit Warning (synthetic warning)\n")
        self.assertIsNone(runner.pest_diagnostics(report, events, 1))
        output = self.output.getvalue()
        self.assertIn("Raw Pest exit status: 1", output)
        self.assertIn("2 tests; 1 passed; 1 skipped; 0 failures/errors; 12 assertions", output)
        self.assertIn("synthetic warning", output)
        self.assertIn("--fail-on-warning is not relaxed", output)

    def test_incomplete_diagnostics_do_not_raise_and_mask_the_original_result(self):
        report = self.root / "missing.xml"
        events = self.root / "missing.log"
        self.assertIsInstance(runner.pest_diagnostics(report, events, 7), runner.RunnerError)
        self.assertIn("Raw Pest exit status: 7", self.output.getvalue())
        self.assertIn("event diagnostics unavailable", self.output.getvalue())
        report.write_text("<broken")
        self.assertIsInstance(runner.pest_diagnostics(report, events, None), runner.RunnerError)
        self.assertIn("interrupted/incomplete", self.output.getvalue())
        self.assertIn("invalid JUnit report", self.output.getvalue())


class DiscoveryTests(FixtureTest):
    def binaries(self):
        bindir = self.root / "pg-bin"
        bindir.mkdir()
        for name in runner.PG_PROGRAMS:
            (bindir / name).touch()
            (bindir / name).chmod(0o700)
        return bindir

    def test_explicit_bindir_and_path_discovery(self):
        bindir = self.binaries()
        for inherited in ({"PG_BINDIR": str(bindir), "PATH": "/fake"}, {"PATH": "/fake"}):
            def which(name, **kwargs):
                return str(self.root / "php") if name == "php" else str(bindir / name)
            with self.subTest(env=inherited), mock.patch.object(runner.shutil, "which", side_effect=which):
                _, programs = runner.discover_binaries(mock.Mock(), inherited)
                self.assertEqual(programs["postgres"], bindir / "postgres")

    def test_pg_config_fallback(self):
        bindir = self.binaries()
        processes = mock.Mock()
        processes.run.return_value = (0, str(bindir) + "\n")
        def which(name, **kwargs):
            return {"php": "/fake/php", "pg_config": "/fake/pg_config"}.get(name)
        with mock.patch.object(runner.shutil, "which", side_effect=which):
            _, programs = runner.discover_binaries(processes, {"PATH": "/fake"})
        self.assertEqual(programs["initdb"], bindir / "initdb")
        self.assertEqual(processes.run.call_args.args[1], ["/fake/pg_config", "--bindir"])

    def test_missing_php_and_postgres_errors(self):
        for found, message in ((None, "PHP CLI not found"), ("/fake/php", "PostgreSQL binaries missing")):
            with self.subTest(message=message), mock.patch.object(runner.shutil, "which", return_value=found):
                with self.assertRaisesRegex(runner.RunnerError, message):
                    runner.discover_binaries(mock.Mock(), {"PATH": "/fake", "PG_BINDIR": "/not-a-pg-bin"})


if __name__ == "__main__":
    unittest.main()
