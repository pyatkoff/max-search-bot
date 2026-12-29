from pathlib import Path
import subprocess
import sys
import tempfile
import unittest


ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / "tools"))
from check_skill_review import lint


SKILL = """---
name: sample-skill
description: Isolated fixture
---
# Проверяемый навык

Перед выпуском читать [доказательства](references/proof.md).

## Готово, когда
Квитанция подтверждает установленную версию.

## Разрешено без вопросов
Читать обезличенный статус.

## Защитные зоны
Не отправлять сообщения, чтобы не затронуть клиентов.

## Владение и NEEDS_OWNER_DECISION
Следующий проверяемый шаг выполняет владелец контура.

## Каноническая норма
См. [регламент](https://github.com/pyatkoff/max-search-bot/blob/main/docs/COORDINATOR_RULES.md).
"""

LONG_RULE = "Владелец проверяет точный статус после обычного выпуска через установленную операцию и записывает результат в текущий план работы."


class SkillReviewTest(unittest.TestCase):
    def setUp(self):
        workspace = tempfile.TemporaryDirectory()
        self.addCleanup(workspace.cleanup)
        self.root = Path(workspace.name) / "sample-skill"
        (self.root / "references").mkdir(parents=True)
        self.write("SKILL.md", SKILL)
        self.write("references/proof.md", "Контрольная квитанция доступна для чтения.\n")

    def write(self, name, content):
        (self.root / name).write_text(content, encoding="utf-8")

    def codes(self):
        return {code: level for level, code, _, _ in lint(self.root)}

    def test_valid_skill_with_canonical_link_and_local_safety(self):
        self.assertEqual(self.codes(), {})

    def test_broken_link(self):
        self.write("SKILL.md", SKILL.replace("proof.md", "missing.md"))
        self.assertIn("broken_local_link", self.codes())

    def test_reference_needs_reading_condition(self):
        self.write("SKILL.md", SKILL.replace("Перед выпуском читать", "Читать"))
        self.assertIn("reference_condition", self.codes())

    def test_orphan_cycle_is_unreachable(self):
        self.write("references/orphan.md", "[Ещё](other.md)\n")
        self.write("references/other.md", "[Назад](orphan.md)\n")
        self.assertIn("orphan_reference", self.codes())

    def test_two_reachable_references(self):
        self.write("references/proof.md", "[Соседняя квитанция](other.md)\n")
        self.write("references/other.md", "Квитанция выпуска.\n")
        self.assertEqual(self.codes(), {})

    def test_repeated_prose_is_review_warning(self):
        self.write("SKILL.md", SKILL + "\n" + LONG_RULE)
        self.write("references/proof.md", LONG_RULE)
        self.assertEqual(self.codes().get("potential_repeated_norm"), "WARN")

    def test_conflicting_named_norm(self):
        self.write("SKILL.md", SKILL + "\n<!-- norm:handoff --> Передавать только квитанцию.")
        self.write("references/proof.md", "<!-- norm:handoff --> Передавать черновик.")
        self.assertEqual(self.codes().get("norm_conflict"), "ERROR")

    def test_readiness_and_safety_sections_are_required(self):
        self.write("SKILL.md", SKILL.replace("Готово, когда", "Итог").replace("Защитные зоны", "Зоны"))
        self.assertTrue({"required_section_1", "required_section_3"} <= self.codes().keys())

    def test_canonical_norm_cannot_point_to_another_repository(self):
        self.write("SKILL.md", SKILL.replace("pyatkoff/max-search-bot", "example/elsewhere"))
        self.assertIn("canonical_norm_link", self.codes())

    def test_paths_and_markers_are_redacted(self):
        sample = "ghp_" + "Z" * 25
        unix_path = "/Users/FixtureName/review"
        win_path = r"C:\Users\FixtureName\review"
        self.write("SKILL.md", SKILL + f"\n{unix_path}\n{win_path}\n{sample}\n")
        output = subprocess.run(
            [sys.executable, str(ROOT / "tools/check_skill_review.py"), str(self.root)],
            text=True,
            capture_output=True,
        )
        self.assertEqual(output.returncode, 1)
        self.assertEqual(output.stdout.count("personal_path"), 2)
        self.assertIn("secret_like", output.stdout)
        for value in (sample, unix_path, win_path):
            self.assertNotIn(value, output.stdout + output.stderr)

    def test_architect_state_must_be_ignored(self):
        (self.root / ".architect").mkdir()
        self.assertIn("architect_not_ignored", self.codes())
        self.write(".gitignore", ".architect/\n")
        self.assertEqual(self.codes(), {})

    def test_architect_state_in_git_index_is_reported_despite_ignore(self):
        (self.root / ".architect").mkdir()
        self.write(".gitignore", ".architect/\n")
        self.write(".architect/review.md", "Synthetic review state")
        git = ["git", "-C", str(self.root)]
        subprocess.run([*git, "init", "-q"], check=True, capture_output=True)
        self.assertEqual(self.codes(), {})
        subprocess.run([*git, "add", "-f", ".architect/review.md"], check=True, capture_output=True)
        self.assertIn("architect_tracked", self.codes())

    def test_architect_ignore_uses_effective_git_rules(self):
        (self.root / ".architect").mkdir()
        self.write(".gitignore", ".architect/\n!.architect/\n")
        subprocess.run(["git", "-C", str(self.root), "init", "-q"], check=True, capture_output=True)
        self.assertIn("architect_not_ignored", self.codes())

    def test_frontmatter_name_must_match_folder(self):
        self.write("SKILL.md", SKILL.replace("name: sample-skill", "name: wrong"))
        self.assertIn("frontmatter_name", self.codes())


if __name__ == "__main__":
    unittest.main()
