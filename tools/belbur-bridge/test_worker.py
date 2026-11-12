import json
import subprocess
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch

import worker


class WorkerTests(unittest.TestCase):
    def issue(self, **extra):
        return dict(number=42, title="[Claude: review] Check", state="open",
                    user={"login": "AdrianOsoro"}, **extra)

    def test_only_explicit_owner_tasks(self):
        issue = self.issue()
        self.assertEqual(worker.task_mode(issue), "review")
        issue["user"]["login"] = "someone-else"
        self.assertIsNone(worker.task_mode(issue))
        issue = self.issue(pull_request={})
        self.assertIsNone(worker.task_mode(issue))
        issue = self.issue()
        issue["state"] = "closed"
        self.assertIsNone(worker.task_mode(issue))
        issue = self.issue()
        issue["title"] = "Ordinary issue"
        self.assertIsNone(worker.task_mode(issue))

    def test_review_excludes_write_and_shell_tools(self):
        args = worker.claude_command("review")
        self.assertEqual(args[args.index("--tools") + 1], "Read,Glob,Grep")
        self.assertNotIn("--bare", args)
        self.assertNotIn("--dangerously-skip-permissions", args)

    def test_structured_result_and_permission_denial(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            fake = root / "claude"
            fake.write_text("#!/usr/bin/env python3\nimport json,sys\nsys.stdin.read()\n"
                            "print(json.dumps({'type':'result','subtype':'success',"
                            "'result':'Validated','is_error':False}))\n")
            fake.chmod(0o700)
            with patch.dict("os.environ", {"PATH": str(root) + ":/usr/bin:/bin"}):
                self.assertEqual(worker.invoke_claude("review", "test", root, root / "log"),
                                 "Validated")
                fake.write_text(fake.read_text().replace("'is_error':False",
                                "'is_error':False,'permission_denials':[{'tool':'Bash'}]"))
                with self.assertRaisesRegex(RuntimeError, "permissions"):
                    worker.invoke_claude("review", "test", root, root / "log")

    def test_failure_is_claimed_and_not_reported_success(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            state = {}
            with patch.object(worker, "ROOT", root), patch.object(worker, "run",
                    side_effect=RuntimeError("offline")), patch.object(worker, "comment") as comment:
                worker.execute(self.issue(), "review", root, state)
                self.assertEqual(state["42"]["status"], "failed")
                self.assertEqual(json.loads((root / "state.json").read_text())["42"]["status"],
                                 "failed")
                self.assertIn("stopped", comment.call_args.args[1])

    def test_publish_real_git_changes_to_local_remote(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            remote, work = root / "remote.git", root / "work"
            subprocess.run(["git", "init", "--bare", str(remote)], check=True, capture_output=True)
            subprocess.run(["git", "init", str(work)], check=True, capture_output=True)
            for key, value in [("user.name", "Test"), ("user.email", "test@example.test")]:
                worker.run(["git", "config", key, value], cwd=work)
            (work / "old.txt").write_text("before")
            worker.run(["git", "add", "."], cwd=work)
            worker.run(["git", "commit", "-m", "initial"], cwd=work)
            worker.run(["git", "remote", "add", "origin", str(remote)], cwd=work)
            (work / "old.txt").write_text("after")
            (work / "new.txt").write_text("new")
            with patch.object(worker, "gh", return_value="https://example.test/pr/1") as gh:
                result = worker.publish(work, "claude/task-42", self.issue(), "Tests passed", "abc")
                self.assertEqual(result, "https://example.test/pr/1")
                self.assertIn("--draft", gh.call_args.args)
            self.assertEqual(worker.run(["git", "status", "--porcelain"], cwd=work), "")
            self.assertTrue(worker.run(["git", "show-ref", "refs/heads/claude/task-42"], cwd=remote))
            (work / "credentials.json").write_text("secret")
            with self.assertRaisesRegex(RuntimeError, "sensitive"):
                worker.publish(work, "claude/task-43", self.issue(), "", "abc")


if __name__ == "__main__":
    unittest.main()
