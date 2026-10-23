"""Pure no-DB/no-subprocess tests; all process, signal and deletion operations are mocked.

python3 -B -m unittest discover -s tests/Support -p customer_import_backup_tests.py
No temporary files, Laravel boot, connections, binary probes or child processes.
"""

import argparse
import base64
from contextlib import contextmanager, nullcontext, redirect_stderr
import copy
import hashlib
import io
import json
from pathlib import Path
import signal
import stat
import subprocess
import sys
from types import SimpleNamespace
import unittest
from unittest import mock

sys.dont_write_bytecode = True
with mock.patch("subprocess.Popen", side_effect=AssertionError("import must not execute processes")):
    import customer_import_backup as backup


class HashTests(unittest.TestCase):
    def test_empty_table_has_zero_rows_and_empty_sha256(self):
        digest = backup.StreamHash()
        digest.write(b"")
        self.assertEqual(digest.result(), {"rows": 0, "sha256": hashlib.sha256(b"").hexdigest()})

    def test_stream_boundaries_duplicates_unicode_and_copy_escapes(self):
        row = '{"line": "one\\\\ntwo", "null": null, "unicode": "é"}\n'.encode("utf-8")
        data = row + row + b'{"line": "\\\\t\\\\\\\\"}\n'
        for width in (1, 2, 7, 65536):
            with self.subTest(width=width):
                digest = backup.StreamHash()
                for start in range(0, len(data), width):
                    digest.write(data[start:start + width])
                self.assertEqual(digest.result(), {"rows": 3, "sha256": hashlib.sha256(data).hexdigest()})

    def test_unterminated_copy_output_fails_closed(self):
        digest = backup.StreamHash()
        digest.write(b"one\ntwo")
        with self.assertRaises(backup.SafetyError):
            digest.result()


class SchemaDiagnosticTests(unittest.TestCase):
    class MemoryStream(io.BytesIO):
        def fileno(self):
            return 77  # Used ONLY with fsync mocked; no real descriptor access.

    class MemoryStore:
        def __init__(self):
            self.path = Path("/private/schema-diagnostic-fixture")
            self.saved = {}
            self.attested = []

        def attest_file(self, name, stream):
            self.attested.append((name, stream))

        def save_diagnostic(self, name, document, limit):
            if name in self.saved:
                raise FileExistsError()
            if len(backup.canonical_json(document)) + 1 > limit:
                raise backup.SafetyError()
            self.saved[name] = document

    def constraint(self, name="sample_not_null", definition="NOT NULL sample", kind="n"):
        return ["constraint", "public", "sample", name, kind, True, False, False, definition]

    def trigger(self, name="sample_trigger", definition="CREATE TRIGGER private_ddl_fixture", enabled="O"):
        return ["trigger", "public", "sample", name, enabled, definition]

    def copy_data(self, records):
        return b"".join(json.dumps(record, ensure_ascii=False).encode("utf-8").replace(b"\\", b"\\\\") + b"\n" for record in records)

    def capture(self, records, filename="fixture.schema-source.copy", limit=backup.MAX_SCHEMA_STREAM_BYTES):
        capture = backup.SchemaCapture(self.MemoryStream(), filename, limit)
        capture.write(self.copy_data(records))
        capture.finish()
        return capture

    def test_copy_decoding_preserves_unicode_newlines_quotes_and_backslashes(self):
        record = self.constraint('odd"name\né', 'CHECK (sample = \'é\\path\\n"quoted"\')\nNOT VALID', "c")
        capture = self.capture([record])
        self.assertEqual(capture.records(), [record])
        self.assertTrue(capture.summary()["complete"])
        self.assertEqual(capture.summary()["sha256"], hashlib.sha256(self.copy_data([record])).hexdigest())

    def test_capture_cap_never_truncates_the_verification_hash(self):
        records = [self.constraint(), self.trigger()]
        data = self.copy_data(records)
        capture = backup.SchemaCapture(self.MemoryStream(), "fixture.schema-source.copy", 17)
        for offset in range(0, len(data), 7):
            capture.write(data[offset:offset + 7])
        self.assertEqual(capture.finish(), {"rows": 2, "sha256": hashlib.sha256(data).hexdigest()})
        self.assertEqual(capture.stream.getvalue(), data[:17])
        summary = capture.summary()
        self.assertEqual(summary["captured_bytes"], 17)
        self.assertTrue(summary["hash_complete"])
        self.assertTrue(summary["truncated"])
        self.assertFalse(summary["complete"])
        with self.assertRaises(backup.SafetyError):
            capture.records()

    def test_all_four_diagnostic_files_have_an_aggregate_four_mb_bound(self):
        self.assertEqual(2 * backup.MAX_SCHEMA_STREAM_BYTES + backup.MAX_SCHEMA_DIFF_BYTES + backup.MAX_FAILURE_BYTES,
                         backup.MAX_DIAGNOSTIC_BYTES)
        self.assertLessEqual(backup.MAX_DIAGNOSTIC_BYTES, 4_000_000)
        store = object.__new__(backup.BackupStore)
        store.save_manifest = mock.Mock()
        with self.assertRaises(backup.SafetyError):
            store.save_diagnostic("fixture.failed.json", {"text": "x" * backup.MAX_FAILURE_BYTES}, backup.MAX_FAILURE_BYTES)
        store.save_manifest.assert_not_called()
        document = {"status": "failed", "verification_passed": False}
        store.save_diagnostic("fixture.failed.json", document, backup.MAX_FAILURE_BYTES)
        store.save_manifest.assert_called_once_with("fixture.failed.json", document)

    def test_pg18_not_null_name_candidates_are_evidence_not_a_hash_exemption(self):
        source, restored = [self.constraint("original_nn")], [self.constraint("generated_nn")]
        comparison = backup.schema_difference(source, restored)
        self.assertEqual(comparison["source_type_counts"], {"constraint:n": 1})
        self.assertEqual(comparison["only_in_source_count"], 1)
        self.assertEqual(comparison["only_in_restored_count"], 1)
        self.assertEqual(comparison["changed_key_count"], 0)
        self.assertEqual(comparison["name_only_candidate_count"], 1)
        candidate = comparison["details"]["name_only_candidates"][0]
        self.assertEqual(candidate["source_names"], ["original_nn"])
        self.assertEqual(candidate["restored_names"], ["generated_nn"])
        self.assertEqual(candidate["types_or_enabled_states"], ["n"])
        self.assertTrue(candidate["diagnostic_only"])
        self.assertFalse(comparison["record_multisets_equal"])
        left, right = self.capture(source), self.capture(restored)
        with self.assertRaises(backup.SafetyError):
            backup.require(left.digest.result() == right.digest.result())

    def test_definition_validation_and_enabled_state_differences_are_not_hidden(self):
        source = [self.constraint(), self.trigger()]
        restored = copy.deepcopy(source)
        restored[0][5] = False
        restored[0][-1] = "NOT NULL different_column"
        restored[1][4] = "D"
        comparison = backup.schema_difference(source, restored)
        changes = {entry["key"]["kind"]: entry for entry in comparison["details"]["changed"]}
        self.assertEqual(set(changes["constraint"]["changed_fields"]), {"validated", "definition"})
        self.assertEqual(changes["trigger"]["changed_fields"], ["enabled"])
        self.assertEqual(comparison["name_only_candidate_count"], 0)
        serialized = backup.canonical_json(comparison)
        self.assertNotIn(b"NOT NULL different_column", serialized)
        self.assertNotIn(b"CREATE TRIGGER private_ddl_fixture", serialized)

    def test_duplicate_multiplicity_and_stream_order_remain_part_of_the_proof(self):
        record = self.constraint()
        comparison = backup.schema_difference([record, record], [record])
        self.assertEqual(comparison["source_duplicate_key_count"], 1)
        self.assertEqual(comparison["changed_key_count"], 1)
        self.assertIn("occurrences", comparison["details"]["changed"][0]["changed_fields"])
        left = self.capture([record, self.trigger()])
        right = self.capture([self.trigger(), record])
        self.assertTrue(backup.schema_difference(left.records(), right.records())["record_multisets_equal"])
        self.assertNotEqual(left.digest.result(), right.digest.result())

    def test_raw_capture_mutation_or_invalid_copy_framing_cannot_be_silently_compared(self):
        capture = self.capture([self.constraint()])
        capture.stream.seek(0)
        capture.stream.write(b"x")
        with self.assertRaises(backup.SafetyError):
            capture.records()
        for value in (b"\\N", b"[\\n]", b"[]\t", b"[]\r", b"[]\n"):
            with self.subTest(value=value), self.assertRaises((backup.SafetyError, ValueError)):
                backup.decode_schema_copy_line(value)

    def test_private_diff_reports_keys_without_printing_names_or_ddl(self):
        source = self.capture([self.constraint("original_nn")])
        restored = self.capture([self.constraint("generated_nn")], "fixture.schema-restored.copy")
        store = self.MemoryStore()
        archive = {"bytes": 100, "sha256": "a" * 64}
        output = io.StringIO()
        with redirect_stderr(output), mock.patch.object(backup, "signed_manifest") as sign:
            name = backup.emit_schema_mismatch(store, "fixture", source, restored, "fixture.dump", archive)
        sign.assert_not_called()
        document = store.saved[name]
        self.assertFalse(document["verification_passed"])
        self.assertFalse(document["exact_schema_streams_match"])
        self.assertEqual(document["archive"]["sha256"], "a" * 64)
        self.assertEqual(document["comparison"]["only_in_source_count"], 1)
        self.assertEqual(len(store.attested), 2)
        self.assertIn("source_only=1", output.getvalue())
        for private_text in ("original_nn", "generated_nn", "NOT NULL sample"):
            self.assertNotIn(private_text, output.getvalue())
        self.assertNotIn(b"NOT NULL sample", backup.canonical_json(document))

    def test_incomplete_captures_are_labelled_and_not_structurally_compared(self):
        source = self.capture([self.constraint()], limit=4)
        restored = self.capture([self.constraint("other")], "fixture.schema-restored.copy")
        store = self.MemoryStore()
        with redirect_stderr(io.StringIO()), mock.patch.object(backup, "schema_difference") as compare:
            name = backup.emit_schema_mismatch(store, "fixture", source, restored, "fixture.dump", {"bytes": 100, "sha256": "a" * 64})
        compare.assert_not_called()
        self.assertFalse(store.saved[name]["comparison"]["complete"])
        self.assertEqual(store.saved[name]["comparison"]["reason"], "schema_capture_truncated_or_incomplete")

    def test_large_private_diff_is_bounded_without_losing_total_counts(self):
        source = [self.constraint("source_" + str(number)) for number in range(100)]
        restored = [self.constraint("restored_" + str(number), "NOT NULL other") for number in range(100)]
        original = {"comparison": backup.schema_difference(source, restored)}
        document = backup.bound_schema_report(original, 2000)
        self.assertLessEqual(len(backup.canonical_json(document)) + 1, 2000)
        self.assertTrue(document["comparison"]["details_truncated"])
        self.assertEqual(document["comparison"]["only_in_source_count"], 100)
        self.assertEqual(len(original["comparison"]["details"]["only_in_source"]), 100)

    def test_failed_manifest_is_unsigned_explicitly_failed_and_has_no_error_messages_or_config(self):
        archive = {"bytes": 100, "sha256": "a" * 64, "password": "synthetic-password", "app_key": "synthetic-key"}
        document = backup.failure_diagnostic("restored constraint and trigger fingerprint",
                                             RuntimeError("synthetic-password synthetic-key row-value"), "fixture.dump", archive)
        self.assertEqual(document["status"], "failed")
        self.assertFalse(document["verification_passed"])
        self.assertFalse(document["migration_authorized"])
        self.assertEqual(document["failure"]["error_class"], "RuntimeError")
        self.assertEqual(document["archive"]["sha256"], "a" * 64)
        self.assertNotIn("signature", document)
        serialized = backup.canonical_json(document)
        for secret in (b"synthetic-password", b"synthetic-key", b"row-value"):
            self.assertNotIn(secret, serialized)
        self.assertFalse(backup.failure_diagnostic("dump", RuntimeError(), "fixture.dump", None)["archive"]["hash_complete"])

    def test_schema_capture_uses_only_fixed_catalog_sql_and_a_private_sink(self):
        capture = backup.SchemaCapture(self.MemoryStream(), "fixture.schema-source.copy")
        store, commands = mock.Mock(), mock.Mock()
        data = self.copy_data([self.constraint()])

        def emit(args, env, seconds, **kwargs):
            self.assertIn(backup.SCHEMA_COPY_SQL, kwargs["data"].decode())
            self.assertIs(kwargs["sink"], capture)
            self.assertNotIn("FROM ONLY", kwargs["data"].decode())
            kwargs["sink"].write(data)
            return 0, b""

        commands.run.side_effect = emit
        with mock.patch.object(backup.os, "fsync") as fsync:
            digest = backup.capture_schema_digest(commands, {"psql": "never-executed"}, {}, 5, store, capture, "00000003-0000001B-1")
        self.assertEqual(digest, {"rows": 1, "sha256": hashlib.sha256(data).hexdigest()})
        fsync.assert_called_once_with(77)
        store.attest_file.assert_called_once_with(capture.filename, capture.stream)


class SchemaEquivalenceTests(unittest.TestCase):
    SOURCE = "CHECK (((status)::text = ANY ((ARRAY['ACTIVE'::character varying, 'INACTIVE'::character varying])::text[])))"
    RESTORED = "CHECK (((status)::text = ANY (ARRAY[('ACTIVE'::character varying)::text, ('INACTIVE'::character varying)::text])))"

    def check(self, definition, name="status_check"):
        return ["constraint", "public", "example", name, "c", True, False, False, definition]

    def trigger(self):
        return ["trigger", "public", "example", "example_trigger", "O", "CREATE TRIGGER example_trigger"]

    def raw_data(self, records):
        return b"".join(json.dumps(record, ensure_ascii=False).encode().replace(b"\\", b"\\\\") + b"\n" for record in records)

    def raw_capture(self, data, limit=backup.MAX_SCHEMA_STREAM_BYTES):
        capture = backup.SchemaCapture(io.BytesIO(), "fixture.schema-source.copy", limit)
        capture.write(data)
        capture.finish()
        return capture

    def capture(self, records, limit=backup.MAX_SCHEMA_STREAM_BYTES):
        return self.raw_capture(self.raw_data(records), limit)

    def compare(self, left, right):
        return backup.compare_schema_captures(self.capture(left), self.capture(right))

    def assert_rejected(self, left, right):
        with self.assertRaises(backup.SafetyError):
            self.compare(left, right)

    def test_exact_approved_direction_preserves_both_raw_hashes_and_captures(self):
        left = self.capture([self.check(self.SOURCE), self.trigger()])
        right = self.capture([self.check(self.RESTORED), self.trigger()])
        left_bytes, right_bytes = left.stream.getvalue(), right.stream.getvalue()
        proof = backup.compare_schema_captures(left, right)
        self.assertEqual(proof["rule_version"], backup.SCHEMA_EQUIVALENCE_RULE)
        self.assertEqual(proof["rule_direction"], "source-whole-array-to-restored-elements")
        self.assertEqual(proof["mode"], "narrow-check-array-cast-equivalence")
        self.assertFalse(proof["raw_schemas_identical"])
        self.assertEqual(proof["matched_normalized_checks"], 1)
        self.assertEqual(proof["records_compared"], 2)
        self.assertTrue(proof["triggers_byte_exact"])
        self.assertEqual(proof["canonical_source"], proof["canonical_restored"])
        self.assertNotEqual(proof["source_raw"], proof["restored_raw"])
        self.assertEqual(proof["source_raw"]["sha256"], hashlib.sha256(left_bytes).hexdigest())
        self.assertEqual(left.stream.getvalue(), left_bytes)
        self.assertEqual(right.stream.getvalue(), right_bytes)
        self.assert_rejected([self.check(self.RESTORED)], [self.check(self.SOURCE)])

    def test_compound_check_counts_checks_not_array_expressions(self):
        left_body, right_body = self.SOURCE[7:-1], self.RESTORED[7:-1]
        source = "CHECK (" + left_body + " AND " + left_body.replace("status", "other_status") + " AND (enabled = false))"
        restored = "CHECK (" + right_body + " AND " + right_body.replace("status", "other_status") + " AND (enabled = false))"
        proof = self.compare([self.check(source)], [self.check(restored)])
        self.assertEqual(proof["matched_normalized_checks"], 1)
        self.assertEqual(proof["source_array_rewrites"], 2)
        changed = restored.replace("enabled = false", "enabled = true")
        self.assert_rejected([self.check(source)], [self.check(changed)])

    def test_a_mixed_reverse_rewrite_is_not_covered_by_the_directional_rule(self):
        left = [self.check(self.SOURCE, "a_check"), self.check(self.RESTORED, "b_check"), self.trigger()]
        right = [self.check(self.RESTORED, "a_check"), self.check(self.SOURCE, "b_check"), self.trigger()]
        self.assert_rejected(left, right)

    def test_unchanged_whole_array_checks_stay_byte_exact_beside_a_permitted_change(self):
        left = [self.check(self.SOURCE, "a_check"), self.check(self.SOURCE, "b_check"), self.trigger()]
        right = [self.check(self.RESTORED, "a_check"), self.check(self.SOURCE, "b_check"), self.trigger()]
        proof = self.compare(left, right)
        self.assertEqual(proof["matched_normalized_checks"], 1)
        self.assertEqual(proof["source_array_rewrites"], 1)
        self.assertEqual(proof["restored_array_rewrites"], 0)
        self.assertTrue(proof["record_keys_and_order_exact"])
        self.assertTrue(proof["constraint_names_types_states_exact"])

    def test_raw_exact_still_requires_no_exception_and_may_have_capped_captures(self):
        records = [self.check(self.SOURCE), self.trigger()]
        left, right = self.capture(records, 3), self.capture(records, 3)
        proof = backup.compare_schema_captures(left, right)
        self.assertTrue(proof["raw_schemas_identical"])
        self.assertEqual(proof["mode"], "raw-exact")
        self.assertEqual(proof["matched_normalized_checks"], 0)
        self.assertIsNone(proof["canonical_source"])

    def test_mutated_values_order_duplicates_or_missing_elements_are_rejected(self):
        variants = [
            self.RESTORED.replace("'ACTIVE'", "'PENDING'"),
            self.RESTORED.replace(", ('INACTIVE'::character varying)::text", ""),
            self.RESTORED.replace("'ACTIVE'", "'TEMP'").replace("'INACTIVE'", "'ACTIVE'").replace("'TEMP'", "'INACTIVE'"),
            self.RESTORED.replace("ARRAY[", "ARRAY[('ACTIVE'::character varying)::text, "),
            self.RESTORED.replace(" = ANY", " <> ALL"),
            self.RESTORED.replace("status", "different_column"),
        ]
        for definition in variants:
            with self.subTest(definition=definition):
                self.assert_rejected([self.check(self.SOURCE)], [self.check(definition)])

    def test_casts_domains_typmods_and_function_elements_are_not_normalized(self):
        variants = [
            self.SOURCE.replace("'ACTIVE'::character varying", "'ACTIVE'::text"),
            self.SOURCE.replace("'ACTIVE'::character varying", "'ACTIVE'::public.status_domain"),
            self.SOURCE.replace("'ACTIVE'::character varying", "'ACTIVE'::character varying(8)"),
            self.SOURCE.replace("'ACTIVE'::character varying", "lower('ACTIVE')::character varying"),
            self.SOURCE.replace("::character varying", "::varchar"),
            self.SOURCE.replace("::text[]", "::public.text_domain[]"),
            self.SOURCE.replace("::text[]", "::character varying[]"),
            self.SOURCE.replace("ARRAY[", "ARRAY[ARRAY["),
        ]
        for definition in variants:
            with self.subTest(definition=definition):
                self.assert_rejected([self.check(definition)], [self.check(self.RESTORED)])
        changed = self.RESTORED.replace("('ACTIVE'::character varying)::text", "('ACTIVE'::character varying)::character varying")
        self.assert_rejected([self.check(self.SOURCE)], [self.check(changed)])

    def test_loopback_and_filename_sentinel_literals_support_any_and_all(self):
        for operator, values in (("ANY", ["127.0.0.1", "::1"]), ("ALL", ["", ".", ".."])):
            source_items = ", ".join("'" + value + "'::character varying" for value in values)
            restored_items = ", ".join("('" + value + "'::character varying)::text" for value in values)
            source = "CHECK ((value)::text = " + operator + " ((ARRAY[" + source_items + "])::text[]))"
            restored = "CHECK ((value)::text = " + operator + " (ARRAY[" + restored_items + "]))"
            proof = self.compare([self.check(source)], [self.check(restored)])
            self.assertEqual(proof["matched_normalized_checks"], 1)
            self.assertEqual(proof["source_array_rewrites"], 1)

    def test_null_escaped_non_ascii_or_unapproved_literals_are_rejected(self):
        for value in ("NULL", "E'ACTIVE'", "U&'ACTIVE'", "'A''CTIVE'", "'A\\CTIVE'", "'ÀCTIVE'", "'ACTIVE VALUE'", "'ACTIVE-VALUE'", "'ACTIVE/VALUE'"):
            source = self.SOURCE.replace("'ACTIVE'::character varying", value + "::character varying")
            restored = self.RESTORED.replace("'ACTIVE'::character varying", value + "::character varying")
            with self.subTest(value=value):
                self.assert_rejected([self.check(source)], [self.check(restored)])
        source = self.SOURCE.replace("'ACTIVE'", "'_ACTIVE.19::1'")
        restored = self.RESTORED.replace("'ACTIVE'", "'_ACTIVE.19::1'")
        self.assertEqual(self.compare([self.check(source)], [self.check(restored)])["matched_normalized_checks"], 1)

    def test_collation_is_rejected_even_when_the_same_collation_is_on_both_sides(self):
        for collation in ('"C"', '"POSIX"', "public.custom_collation"):
            source = self.SOURCE.replace("(status)::text", "((status)::text COLLATE " + collation + ")")
            restored = self.RESTORED.replace("(status)::text", "((status)::text COLLATE " + collation + ")")
            with self.subTest(collation=collation):
                self.assert_rejected([self.check(source)], [self.check(restored)])
        source = self.SOURCE.replace("'ACTIVE'::character varying", "('ACTIVE'::character varying COLLATE \"C\")")
        self.assert_rejected([self.check(source)], [self.check(self.RESTORED)])

    def test_pattern_inside_sql_strings_or_quoted_identifiers_is_not_code(self):
        for quote in ("'", '"'):
            source_fragment = self.SOURCE[7:-1].replace(quote, quote + quote)
            restored_fragment = self.RESTORED[7:-1].replace(quote, quote + quote)
            source = "CHECK (note = " + quote + source_fragment + quote + ")"
            restored = "CHECK (note = " + quote + restored_fragment + quote + ")"
            self.assertEqual(backup.canonical_check_definition(source), (source, 0))
            self.assert_rejected([self.check(source)], [self.check(restored)])
        for definition in (self.SOURCE + " -- comment", self.SOURCE + " /* comment */", "CHECK ($tag$" + self.SOURCE + "$tag$)"):
            self.assertEqual(backup.canonical_check_definition(definition), (definition, 0))

    def test_missing_renamed_or_retyped_constraints_and_changed_flags_are_rejected(self):
        left = [self.check(self.SOURCE), self.trigger()]
        right = [self.check(self.RESTORED), self.trigger()]
        self.assert_rejected(left, right[1:])
        for index, value in ((0, "trigger"), (1, "other_schema"), (2, "other_table"), (3, "other_name"),
                             (4, "n"), (5, False), (6, True), (7, True)):
            mutated = copy.deepcopy(right)
            mutated[0][index] = value
            with self.subTest(index=index):
                self.assert_rejected(left, mutated)
        non_check_source, non_check_restored = self.check(self.SOURCE), self.check(self.RESTORED)
        non_check_source[4] = non_check_restored[4] = "n"
        self.assert_rejected([non_check_source], [non_check_restored])

    def test_trigger_state_definition_or_presence_changes_are_always_rejected(self):
        left, right = [self.check(self.SOURCE), self.trigger()], [self.check(self.RESTORED), self.trigger()]
        for index, value in ((3, "renamed_trigger"), (4, "D"), (4, "R"), (4, "A"), (5, "CREATE TRIGGER changed")):
            mutated = copy.deepcopy(right)
            mutated[1][index] = value
            with self.subTest(index=index, value=value):
                self.assert_rejected(left, mutated)
        self.assert_rejected(left, right[:1])
        left[1][-1], right[1][-1] = self.SOURCE, self.RESTORED
        self.assert_rejected(left, right)

    def test_duplicate_keys_and_order_changes_are_not_an_equivalence_exception(self):
        self.assert_rejected([self.check(self.SOURCE)] * 2, [self.check(self.RESTORED)] * 2)
        self.assert_rejected([self.check(self.SOURCE), self.trigger()], [self.trigger(), self.check(self.RESTORED)])

    def test_wire_bytes_outside_the_approved_definition_rewrite_are_exact(self):
        source = self.raw_capture(self.raw_data([self.check(self.SOURCE)]))
        changed = self.raw_data([self.check(self.RESTORED)]).replace(b'["constraint", ', b'["constraint",', 1)
        with self.assertRaises(backup.SafetyError):
            backup.compare_schema_captures(source, self.raw_capture(changed))
        changed = self.raw_data([self.check(self.RESTORED)]).replace(b"ACTIVE", b"\\\\u0041CTIVE", 1)
        with self.assertRaises(backup.SafetyError):
            backup.compare_schema_captures(source, self.raw_capture(changed))

    def test_truncated_or_modified_capture_cannot_justify_raw_inequality(self):
        source = self.capture([self.check(self.SOURCE)], 8)
        restored = self.capture([self.check(self.RESTORED)])
        with self.assertRaises(backup.SafetyError):
            backup.compare_schema_captures(source, restored)
        source = self.capture([self.check(self.SOURCE)])
        source.stream.seek(0)
        source.stream.write(b"x")
        with self.assertRaises(backup.SafetyError):
            backup.compare_schema_captures(source, restored)

    def test_rule_count_raw_inequality_and_both_hashes_are_signed(self):
        source, restored = self.capture([self.check(self.SOURCE)]), self.capture([self.check(self.RESTORED)])
        proof = backup.compare_schema_captures(source, restored)
        payload = {"format": "customer-import-backup/v2", "constraints_triggers": {
            "source_raw": source.digest.result(), "restored_raw": restored.digest.result(), "comparison": proof}}
        key = b"k" * 32
        document = backup.signed_manifest(payload, key)
        self.assertTrue(backup.verify_manifest(document, key))
        self.assertFalse(document["payload"]["constraints_triggers"]["comparison"]["raw_schemas_identical"])
        for field, value in (("rule_version", "unapproved/v9"), ("matched_normalized_checks", 0), ("raw_schemas_identical", True)):
            changed = copy.deepcopy(document)
            changed["payload"]["constraints_triggers"]["comparison"][field] = value
            self.assertFalse(backup.verify_manifest(changed, key))
        changed = copy.deepcopy(document)
        changed["payload"]["constraints_triggers"]["restored_raw"]["sha256"] = "0" * 64
        self.assertFalse(backup.verify_manifest(changed, key))


class SqlTests(unittest.TestCase):
    def test_quoted_identifiers_do_not_become_sql_or_psql_commands(self):
        schema = 'odd"schema'
        table = 'x"; DROP DATABASE other; --\n\\! touch forbidden'
        sql = backup.table_copy_sql({"schema": schema, "table": table})
        self.assertIn('FROM ONLY "odd""schema"."x""; DROP DATABASE other; --\n\\! touch forbidden" AS r', sql)
        self.assertIn('ORDER BY (to_jsonb(r.*)::text) COLLATE "C"', sql)
        self.assertIn("FORMAT text, ENCODING 'UTF8'", sql)
        self.assertNotIn("DISTINCT", sql)

    def test_whole_row_reference_cannot_be_shadowed_by_a_column_named_r(self):
        sql = backup.table_copy_sql({"schema": "public", "table": "r"})
        self.assertIn('SELECT to_jsonb(r.*)::text FROM ONLY "public"."r" AS r', sql)
        self.assertEqual(sql.count("to_jsonb(r.*)"), 2)
        self.assertNotIn("to_jsonb(r)", sql)

    def test_snapshot_import_precedes_all_queries(self):
        sql = backup.read_transaction("SELECT 1;", "00000003-0000001B-1").decode()
        self.assertTrue(sql.startswith("BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY;\nSET TRANSACTION SNAPSHOT"))
        for setting in ("TIME ZONE 'UTC'", "row_security = off", "DateStyle = 'ISO, YMD'",
                        "bytea_output = 'hex'", "extra_float_digits = 3", "search_path = pg_catalog"):
            self.assertIn(setting, sql)
        self.assertTrue(sql.endswith("SELECT 1;\nROLLBACK;\n"))

    def test_snapshot_injection_and_non_snapshot_ids_rejected(self):
        for value in ("", "1", "00000003-0000001B-1'; COMMIT;", "../snapshot", None):
            if value is None:
                continue  # None intentionally selects an independent read-only transaction.
            with self.subTest(value=value), self.assertRaises(backup.SafetyError):
                backup.read_transaction("SELECT 1;", value)

    def test_literals_identifiers_and_file_leaves_fail_closed(self):
        self.assertEqual(backup.literal("o'hare"), "'o''hare'")
        self.assertEqual(backup.identifier('a"b'), '"a""b"')
        for value in ("", "../dump", "/tmp/dump", "a/b", "a\\b", "a..b", "a\n", "-option", "nul\0"):
            with self.subTest(value=value), self.assertRaises(backup.SafetyError):
                backup.safe_leaf(value)
        for value in (None, "\x00", "contains\x00nul"):
            with self.subTest(value=value), self.assertRaises(backup.SafetyError):
                backup.identifier(value)
        self.assertEqual(backup.safe_leaf("20261020T120000000001Z-abc123.dump"), "20261020T120000000001Z-abc123.dump")

    def test_database_creation_is_new_name_with_locale_and_quoted_owner(self):
        database = {"owner": 'role"one', "encoding": "UTF8", "collate": "C", "ctype": "C",
                    "locale_provider": "c", "locale": None}
        sql = backup.database_sql(database)
        self.assertTrue(sql.startswith('CREATE DATABASE "customer_import_backup_verify" WITH TEMPLATE template0'))
        self.assertIn('OWNER "role""one"', sql)
        self.assertNotIn("belbur_aqua_dev", sql)
        self.assertNotIn("DROP", sql)
        database.update(locale_provider="i", locale="en-US")
        self.assertIn("LOCALE_PROVIDER icu", backup.database_sql(database))
        self.assertIn("ICU_LOCALE 'en-US'", backup.database_sql(database))
        database.update(locale_provider="b", locale="C.UTF-8")
        self.assertIn("BUILTIN_LOCALE 'C.UTF-8'", backup.database_sql(database))
        database["locale_provider"] = "unexpected"
        with self.assertRaises(backup.SafetyError):
            backup.database_sql(database)

    def test_guard_includes_directory_socket_only_and_cluster_system_id(self):
        runtime = SimpleNamespace(data=Path("/private/tmp/cib-fixture/data"))
        guard = backup.owned_guard_sql(runtime, "123456789")
        for expected in ("data_directory", str(runtime.data), "inet_server_addr() IS NOT NULL",
                         "listen_addresses", "pg_control_system()", "123456789", "RAISE EXCEPTION"):
            self.assertIn(expected, guard)
        with self.assertRaises(backup.SafetyError):
            backup.owned_guard_sql(runtime, "123'; END")


class ManifestTests(unittest.TestCase):
    def setUp(self):
        self.key = b"k" * 32
        self.payload = {"format": "customer-import-backup/v1", "archive": {"sha256": "a" * 64},
                        "tables": [{"schema": "public", "table": "é", "rows": 2, "sha256": "b" * 64}],
                        "restore": {"passed": True, "passed_utc": "2026-10-20T12:00:00Z"}}

    def test_canonical_serialization_is_ascii_sorted_and_stable(self):
        self.assertEqual(backup.canonical_json({"z": "é", "a": 1}), b'{"a":1,"z":"\\u00e9"}')
        document = backup.signed_manifest(self.payload, self.key)
        self.assertTrue(backup.verify_manifest(json.loads(backup.canonical_json(document)), self.key))
        self.assertNotIn(self.key.decode(), backup.canonical_json(document).decode())

    def test_archive_counts_and_restore_result_are_authenticated(self):
        for change in ("archive", "count", "restore"):
            document = backup.signed_manifest(copy.deepcopy(self.payload), self.key)
            if change == "archive":
                document["payload"]["archive"]["sha256"] = "c" * 64
            elif change == "count":
                document["payload"]["tables"][0]["rows"] += 1
            else:
                document["payload"]["restore"]["passed"] = False
            self.assertFalse(backup.verify_manifest(document, self.key))
        self.assertFalse(backup.verify_manifest(backup.signed_manifest(self.payload, self.key), b"x" * 32))

    def test_bad_signature_shapes_and_non_ascii_do_not_raise(self):
        original = backup.signed_manifest(self.payload, self.key)
        for value in (None, "é" * 64, "g" * 64, "", "0" * 63):
            document = copy.deepcopy(original)
            document["signature"]["value"] = value
            self.assertFalse(backup.verify_manifest(document, self.key))
        for value in (None, [], {}, {"payload": self.payload, "signature": []}, dict(original, extra=True)):
            self.assertFalse(backup.verify_manifest(value, self.key))
        document = copy.deepcopy(original)
        document["signature"]["domain"] = "another-domain"
        self.assertFalse(backup.verify_manifest(document, self.key))
        document["payload"]["invalid"] = float("nan")
        self.assertFalse(backup.verify_manifest(document, self.key))

    def test_key_uses_laravel_base64_or_raw_bytes_and_requires_32_bytes(self):
        encoded = "base64:" + base64.b64encode(self.key).decode()
        self.assertEqual(backup.decode_app_key(encoded), self.key)
        self.assertEqual(backup.decode_app_key(self.key.decode()), self.key)
        for value in (None, "", "short", "base64:bad!!", "base64:" + base64.b64encode(b"x" * 16).decode()):
            with self.subTest(value=value), self.assertRaises((backup.SafetyError, ValueError)):
                backup.decode_app_key(value)


class SourceIdentityTests(unittest.TestCase):
    def response(self):
        return {
            "ok": True,
            "config": {"app_env": "local", "driver": "pgsql", "database": "belbur_aqua_dev", "host": "127.0.0.1",
                       "port": 5432, "username": "source_role", "password": "synthetic-secret", "sslmode": "prefer",
                       "app_key": "k" * 32, "configuration_cached": False},
            "identity": {"database": "belbur_aqua_dev", "session_user": "source_role", "current_user": "source_role",
                         "server_address": "127.0.0.1", "server_port": 5432, "in_recovery": False,
                         "encoding": "UTF8", "transaction_read_only": "on", "transaction_isolation": "repeatable read",
                         "server_version_num": 180000, "data_directory": "/source/owned-by-postgres", "system_identifier": "12345"},
            "database": {}, "tables": [], "roles": ["source_role"], "snapshot": "00000003-0000001B-1",
        }

    def test_valid_identity_and_effective_key(self):
        self.assertEqual(backup.validate_source(self.response()), b"k" * 32)

    def test_wrong_actual_identity_never_passes(self):
        for field, value in (("database", "postgres"), ("session_user", "other"), ("current_user", "other"),
                             ("server_address", "192.0.2.1"), ("server_port", 6543), ("in_recovery", True),
                             ("encoding", "LATIN1"), ("transaction_read_only", "off"),
                             ("transaction_isolation", "read committed"), ("server_version_num", 170009),
                             ("data_directory", "relative/path"), ("system_identifier", "not-an-id")):
            response = self.response()
            response["identity"][field] = value
            with self.subTest(field=field), self.assertRaises(backup.SafetyError):
                backup.validate_source(response)

    def test_nonlocal_effective_configuration_fails_before_backup(self):
        for field, value in (("app_env", "testing"), ("database", "other"), ("driver", "mysql"),
                             ("host", "remote.invalid"), ("configuration_cached", "false")):
            response = self.response()
            response["config"][field] = value
            with self.subTest(field=field), self.assertRaises(backup.SafetyError):
                backup.validate_source(response)


class EnvironmentTests(unittest.TestCase):
    def setUp(self):
        self.runtime = SimpleNamespace(path=Path("/private/tmp/cib-fixture"))
        self.clean = backup.clean_environment(self.runtime, "/reviewed/bin:/usr/bin")
        self.config = {"app_env": "local", "driver": "pgsql", "database": "belbur_aqua_dev",
                       "host": "127.0.0.1", "port": 5432, "username": "source_role",
                       "password": "synthetic-secret", "sslmode": "prefer"}

    def test_owned_children_never_inherit_source_secrets_or_testing_environment(self):
        inherited = {"APP_ENV": "testing", "APP_KEY": "synthetic-key", "DB_PASSWORD": "synthetic-secret",
                     "DB_URL": "synthetic-url", "PGSERVICE": "untrusted-service", "PGHOST": "remote.invalid",
                     "PGPASSWORD": "untrusted-password", "PHPRC": "/user/ini", "DYLD_INSERT_LIBRARIES": "hook",
                     "SENTRY_DSN": "external", "DATABASE_URL": "other-url"}
        with mock.patch.dict("os.environ", inherited, clear=True):
            clean = backup.clean_environment(self.runtime, "/reviewed/bin")
            php = backup.source_php_environment(clean, inherited)
            source = backup.source_pg_environment(clean, self.config, 30000)
            owned = backup.owned_pg_environment(clean, self.runtime)
        self.assertEqual(php["APP_ENV"], "testing")  # Must reject later; never silently force local.
        self.assertEqual(php["DB_URL"], "synthetic-url")
        self.assertEqual(php["DATABASE_URL"], "other-url")
        self.assertEqual(source["PGPASSWORD"], "synthetic-secret")
        self.assertIn("default_transaction_read_only=on", source["PGOPTIONS"])
        self.assertEqual(owned["PGHOST"], str(self.runtime.path / "socket"))
        self.assertEqual(owned["PGUSER"], "postgres")
        for key in ("APP_ENV", "APP_KEY", "DB_PASSWORD", "DB_URL", "DATABASE_URL", "PGPASSWORD", "PGSERVICE",
                    "PHPRC", "DYLD_INSERT_LIBRARIES", "SENTRY_DSN"):
            self.assertNotIn(key, owned)
            self.assertNotIn(key, clean)
        self.assertNotIn("PGSERVICE", php)
        self.assertNotIn("PGSERVICE", source)
        self.assertNotIn("APP_ENV", backup.source_php_environment(clean, {}))
        self.assertEqual(owned["PGTZ"], "UTC")

    def test_unapproved_sources_and_libpq_override_vectors_are_rejected(self):
        for key, value in (("app_env", "testing"), ("app_env", "production"), ("database", "postgres"),
                           ("driver", "mysql"), ("host", "localhost"), ("host", "remote.invalid"),
                           ("host", "127.0.0.1,remote.invalid"), ("host", "/tmp"), ("port", "5432"),
                           ("port", True), ("port", 0), ("port", 65536), ("sslmode", "bogus"),
                           ("username", ""), ("password", "nul\0")):
            config = dict(self.config, **{key: value})
            with self.subTest(key=key, value=value), self.assertRaises(backup.SafetyError):
                backup.source_pg_environment(self.clean, config, 30000)
        config = dict(self.config, host="::1")
        self.assertEqual(backup.source_pg_environment(self.clean, config, 30000)["PGHOSTADDR"], "::1")


class ProcessCleanupTests(unittest.TestCase):
    def process(self):
        process = mock.Mock(pid=12345)
        process.stdin, process.stdout, process.stderr = mock.Mock(), mock.Mock(), mock.Mock()
        return process

    def assert_pipes_closed(self, process):
        for pipe in (process.stdin, process.stdout, process.stderr):
            pipe.close.assert_called_once_with()

    def test_completed_or_reaped_process_is_never_signalled(self):
        for status in (0, 1, -signal.SIGTERM):
            process = self.process()
            process.returncode = status
            process.poll.return_value = status
            with self.subTest(status=status), mock.patch.object(backup.os, "killpg") as killpg:
                backup.stop_command(process)
            killpg.assert_not_called()
            process.wait.assert_not_called()
            self.assert_pipes_closed(process)

    def test_successful_term_wait_never_sends_a_later_group_signal(self):
        process = self.process()
        process.poll.side_effect = [None, 0]
        process.wait.return_value = 0
        with mock.patch.object(backup.os, "killpg") as killpg:
            backup.stop_command(process)
        killpg.assert_called_once_with(process.pid, signal.SIGTERM)
        process.wait.assert_called_once_with(timeout=1)
        self.assert_pipes_closed(process)

    def test_exit_between_term_timeout_and_escalation_is_not_signalled_again(self):
        process = self.process()
        process.poll.side_effect = [None, 0, 0]
        process.wait.side_effect = subprocess.TimeoutExpired("mock-command", 1)
        with mock.patch.object(backup.os, "killpg") as killpg:
            backup.stop_command(process)
        killpg.assert_called_once_with(process.pid, signal.SIGTERM)
        process.wait.assert_called_once_with(timeout=1)
        self.assert_pipes_closed(process)

    def test_escalation_only_targets_a_still_unreaped_child(self):
        process = self.process()
        process.poll.side_effect = [None, None, -signal.SIGKILL]
        process.wait.side_effect = [subprocess.TimeoutExpired("mock-command", 1), -signal.SIGKILL]
        with mock.patch.object(backup.os, "killpg") as killpg:
            backup.stop_command(process)
        self.assertEqual(killpg.call_args_list, [mock.call(process.pid, signal.SIGTERM), mock.call(process.pid, signal.SIGKILL)])
        self.assertEqual(process.wait.call_args_list, [mock.call(timeout=1), mock.call(timeout=2)])
        self.assert_pipes_closed(process)

    def test_failed_termination_preserves_tracked_child_ownership(self):
        process = self.process()
        process.poll.return_value = None
        process.wait.side_effect = subprocess.TimeoutExpired("mock-command", 1)
        commands = backup.Commands(backup.ROOT, 123)
        commands.children.add(process)
        with mock.patch.object(backup.os, "killpg"), self.assertRaises(backup.SafetyError):
            commands.reap(process)
        self.assertIn(process, commands.children)
        self.assertTrue(commands.cleanup_uncertain)
        for pipe in (process.stdin, process.stdout, process.stderr):
            pipe.close.assert_not_called()


class CleanupDeadlineTests(unittest.TestCase):
    @contextmanager
    def fake_signals(self):
        original = {sig: mock.sentinel.original_handler for sig in (signal.SIGINT, signal.SIGTERM, signal.SIGALRM)}
        handlers = dict(original)

        def install(sig, handler):
            previous = handlers[sig]
            handlers[sig] = handler
            return previous

        with mock.patch.object(backup.signal, "getsignal", side_effect=handlers.__getitem__), \
                mock.patch.object(backup.signal, "signal", side_effect=install), \
                mock.patch.object(backup.signal, "setitimer") as timer, \
                mock.patch.object(backup, "deferred_signals", side_effect=nullcontext):
            yield handlers, timer, original

    def test_cleanup_arms_its_own_alarm_and_restores_handlers(self):
        with mock.patch.object(backup.time, "monotonic", return_value=100), self.fake_signals() as (handlers, timer, original):
            with backup.cleanup_signals(5) as cleanup:
                self.assertEqual(cleanup.end, 105)
                self.assertEqual(handlers[signal.SIGINT], signal.SIG_IGN)
                self.assertEqual(handlers[signal.SIGTERM], signal.SIG_IGN)
                self.assertEqual(handlers[signal.SIGALRM], cleanup.alarm)
                self.assertEqual(timer.call_args, mock.call(signal.ITIMER_REAL, 5))
            self.assertEqual(handlers, original)
            self.assertEqual(timer.call_args, mock.call(signal.ITIMER_REAL, 0))

    def test_alarm_expiry_is_latched_even_if_the_exception_was_caught(self):
        with mock.patch.object(backup.time, "monotonic", return_value=100), self.fake_signals() as (handlers, _, _):
            with backup.cleanup_signals(5) as cleanup:
                with self.assertRaises(backup.CleanupTimedOut):
                    handlers[signal.SIGALRM](signal.SIGALRM, None)
                self.assertTrue(cleanup.expired)
                with self.assertRaises(backup.CleanupTimedOut):
                    cleanup.check()

    def test_expired_deadline_refuses_removal_before_any_filesystem_operation(self):
        runtime = object.__new__(backup.OwnedRuntime)
        runtime.verify = mock.Mock()
        with mock.patch.object(backup.time, "monotonic", return_value=100) as clock:
            cleanup = backup.CleanupDeadline(5)
            clock.return_value = 106
            with mock.patch.object(backup.os, "listdir") as listing, \
                    mock.patch.object(backup.shutil, "rmtree") as remove, self.assertRaises(backup.CleanupTimedOut):
                runtime.remove(cleanup)
        runtime.verify.assert_not_called()
        listing.assert_not_called()
        remove.assert_not_called()

    def test_timeout_during_child_traversal_keeps_the_owned_root_and_does_not_retry(self):
        runtime = object.__new__(backup.OwnedRuntime)
        runtime.verify = mock.Mock()
        runtime.fd, runtime.parent_fd, runtime.name = 77, 88, "cib-fixture"
        with mock.patch.object(backup.time, "monotonic", return_value=100):
            cleanup = backup.CleanupDeadline(5)
            with mock.patch.object(backup.os, "listdir", return_value=["data", "socket"]), \
                    mock.patch.object(backup.os, "stat", return_value=SimpleNamespace(st_mode=stat.S_IFDIR)), \
                    mock.patch.object(backup.os, "unlink") as unlink, \
                    mock.patch.object(backup.os, "rmdir") as rmdir, \
                    mock.patch.object(backup.shutil, "rmtree", avoids_symlink_attacks=True) as remove:
                remove.side_effect = lambda *args, **kwargs: cleanup.alarm(signal.SIGALRM, None)
                with self.assertRaises(backup.CleanupTimedOut):
                    runtime.remove(cleanup)
        remove.assert_called_once_with("data", dir_fd=77)
        unlink.assert_not_called()
        rmdir.assert_not_called()

    def test_deadline_exhausted_by_commands_prevents_shutdown_and_deletion(self):
        runtime = mock.Mock(path=Path("/private/tmp/cib-fixture"))
        commands, cluster = mock.Mock(), mock.Mock()
        with mock.patch.object(backup.time, "monotonic", return_value=100) as clock:
            cleanup = backup.CleanupDeadline(5)
            commands.close.side_effect = lambda **kwargs: setattr(clock, "return_value", 106)
            with mock.patch.object(backup, "cleanup_signals", return_value=nullcontext(cleanup)), redirect_stderr(io.StringIO()) as output:
                self.assertFalse(backup.cleanup_owned(runtime, commands, cluster))
        cluster.shutdown.assert_not_called()
        runtime.remove.assert_not_called()
        runtime.close.assert_called_once_with()
        self.assertIn("RETAINED remaining owned runtime", output.getvalue())
        self.assertIn("CleanupTimedOut", output.getvalue())

    def test_successful_cleanup_orders_shutdown_before_removal(self):
        runtime = mock.Mock(path=Path("/private/tmp/cib-fixture"))
        commands, cluster = mock.Mock(), mock.Mock()
        order = []
        commands.close.side_effect = lambda **kwargs: order.append("commands")
        cluster.shutdown.side_effect = lambda deadline: order.append("shutdown")
        runtime.remove.side_effect = lambda deadline: order.append("remove")
        runtime.close.side_effect = lambda: order.append("close")
        with mock.patch.object(backup.time, "monotonic", return_value=100):
            cleanup = backup.CleanupDeadline(5)
            with mock.patch.object(backup, "cleanup_signals", return_value=nullcontext(cleanup)):
                self.assertTrue(backup.cleanup_owned(runtime, commands, cluster))
        self.assertEqual(order, ["commands", "shutdown", "remove", "close"])
        commands.close.assert_called_once_with(cleanup=cleanup)
        cluster.shutdown.assert_called_once_with(cleanup)
        runtime.remove.assert_called_once_with(cleanup)


class InventoryAndVersionTests(unittest.TestCase):
    def test_all_physical_table_kinds_are_supported_but_foreign_tables_are_not(self):
        tables = [{"schema": "public", "table": kind, "kind": kind} for kind in ("r", "p", "m")]
        self.assertEqual(backup.validated_tables(tables), tables)
        for invalid in ([tables[0], tables[0]], [{"schema": "public", "table": "foreign", "kind": "f"}],
                        [{"schema": "pg_catalog", "table": "x", "kind": "r"}],
                        [{"schema": "information_schema", "table": "x", "kind": "r"}],
                        [{"schema": "public", "table": "x", "kind": "r", "extra": True}]):
            with self.assertRaises(backup.SafetyError):
                backup.validated_tables(invalid)

    def test_version_requires_stable_postgres_18_and_preserves_patch(self):
        self.assertEqual(backup.pg_version(b"pg_dump (PostgreSQL) 18.0\n"), 180000)
        self.assertEqual(backup.pg_version(b"postgres (PostgreSQL) 18.4 (Homebrew)\n"), 180004)
        for value in (b"postgres (PostgreSQL) 17.9", b"postgres (PostgreSQL) 18beta1",
                      b"postgres (PostgreSQL) 18.0rc1", b"postgres (PostgreSQL) 19.0", b"18.0"):
            with self.subTest(value=value), self.assertRaises(backup.SafetyError):
                backup.pg_version(value)

    def test_parser_failure_never_echoes_unknown_argument_contents(self):
        parser = backup.PrivateArgumentParser(prog="backup")
        output = io.StringIO()
        with redirect_stderr(output), self.assertRaises(SystemExit) as error:
            parser.parse_args(["--password=synthetic-secret"])
        self.assertEqual(error.exception.code, 2)
        self.assertNotIn("synthetic-secret", output.getvalue())
        for value in ("0", "-1", "86401", "secret-not-a-number"):
            with self.assertRaises(argparse.ArgumentTypeError):
                backup.bounded_integer(value)


if __name__ == "__main__":
    unittest.main()
