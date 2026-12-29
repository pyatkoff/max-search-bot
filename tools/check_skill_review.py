"""Offline review checks for one changed AnyTour skill package.

After reviewing the exact skill diff and checking out its head, run
python3 tools/check_skill_review.py SKILL_DIR. Run the synthetic tests with
python3 -B tests/test_skill_review.py. No runtime or CI configuration is needed.
Exit 1 means a structural error. WARN lines need reviewer judgment. The check
reads UTF-8 Markdown and never executes a referenced file or follows a link.
File index 0 is SKILL.md. Other indices follow sorted Markdown paths in
references, scripts, assets and evals, in that order. Required section numbers
follow SECTIONS below. Use inline Markdown links. Conditions belong on the same
line as each top-level reference link. Use optional <!-- norm:id --> markers
before the statement on the same line to detect differing text for one rule.
These checks do not determine whether two rules mean the same thing.
"""

import argparse
from pathlib import Path
import posixpath
import re
import subprocess
import sys
from urllib.parse import unquote


DIRECTORIES = ("references", "scripts", "assets", "evals")
LINK = re.compile(r"\[[^\]\n]+\]\(([^\s)]+)\)")
HEADING = re.compile(r"^#{1,6}\s+(.+?)\s*$")
CONDITION = re.compile(r"\b(?:перед|при|если|когда|до|before|when|if)\b", re.I)
PRIVATE_PATH = re.compile(r"(?:/Users/|/home/|[A-Za-z]:\\Users\\)[^\s/\\`]+", re.I)
SECRET = re.compile(
    r"\b(?:gh[pousr]_[A-Za-z0-9]{20,}|github_pat_[A-Za-z0-9_]{20,}|"
    r"sk-[A-Za-z0-9_-]{20,}|AKIA[A-Z0-9]{16})\b"
    r"|-----BEGIN [A-Z ]*PRIVATE KEY-----"
    r"|\b(?:password|client_secret|api_key|access_token)\s*[:=]\s*['\"][^'\"\n]{12,}['\"]",
    re.I,
)
NORM = re.compile(r"^<!-- norm:([a-z0-9-]+) -->\s*(\S.*)$")
CANONICAL = re.compile(
    r"^(?:https://github\.com/pyatkoff/max-search-bot/blob/(?:main|[a-f0-9]{40})/|(?:\.\./)*)"
    r"docs/COORDINATOR_RULES\.md(?:#.*)?$"
)
SECTIONS = (
    "Готово, когда",
    "Разрешено без вопросов",
    "Защитные зоны",
    "Владение и NEEDS_OWNER_DECISION",
    "Каноническая норма",
)


def architect_finding(root):
    command = ["git", "-c", "core.fsmonitor=false", "-C", str(root)]

    def git(*args):
        return subprocess.run(
            [*command, *args], stdin=subprocess.DEVNULL,
            stdout=subprocess.PIPE, stderr=subprocess.DEVNULL, timeout=5,
        )

    state_exists = (root / ".architect").exists() or (root / ".architect").is_symlink()
    try:
        worktree = git("rev-parse", "--is-inside-work-tree")
        if worktree.returncode == 0 and worktree.stdout.strip() == b"true":
            index = git("ls-files", "-z", "--", ".architect")
            if index.returncode:
                return "architect_git_unavailable"
            if index.stdout:
                return "architect_tracked"
            if not state_exists:
                return None
            ignored = git("check-ignore", "-q", "--", ".architect/")
            if ignored.returncode not in (0, 1):
                return "architect_git_unavailable"
            return None if ignored.returncode == 0 else "architect_not_ignored"
    except FileNotFoundError:
        pass
    except (OSError, subprocess.TimeoutExpired):
        return "architect_git_unavailable"
    if not state_exists:
        return None
    # Exported skill packages have no Git index. Check their local ignore entry.
    ignore = root / ".gitignore"
    try:
        if not ignore.is_symlink() and re.search(
            r"^/?\.architect/?\s*$", ignore.read_text(encoding="utf-8"), re.M
        ):
            return None
    except (OSError, UnicodeError):
        pass
    return "architect_not_ignored"


def lint(root):
    findings = []

    def report(code, file=0, line=0, level="ERROR"):
        findings.append((level, code, file, line))

    if not (root / "SKILL.md").is_file() or (root / "SKILL.md").is_symlink():
        report("skill_file")
        return findings
    files = [root / "SKILL.md"]
    references = set()
    for folder in DIRECTORIES:
        if (root / folder).is_symlink():
            report("symlink_directory")
            continue
        for path in sorted((root / folder).rglob("*")):
            if path.is_file() and not path.is_symlink() and path.suffix == ".md":
                files.append(path)
                if folder == "references":
                    references.add(path.relative_to(root).as_posix())

    routes = {}
    sections = {}
    seen_norms = {}
    seen_segments = {}
    reported_duplicates = set()
    for file, path in enumerate(files):
        try:
            lines = path.read_text(encoding="utf-8").splitlines()
        except (OSError, UnicodeError):
            report("unreadable_markdown", file)
            continue
        if file == 0:
            end = lines.index("---", 1) if lines[:1] == ["---"] and "---" in lines[1:] else 0
            names = [line[5:].strip().strip("\"'") for line in lines[1:end] if line.startswith("name:")]
            if names != [root.name] or not re.fullmatch(r"[a-z0-9]+(?:-[a-z0-9]+)*", root.name):
                report("frontmatter_name")
            if not any(re.match(r"^description:\s*\S", line) for line in lines[1:end]):
                report("frontmatter_description")

        section = None
        fenced = False
        origin_path = path.relative_to(root).as_posix()
        for number, line in enumerate(lines, 1):
            if PRIVATE_PATH.search(line):
                report("personal_path", file, number)
            if SECRET.search(line):
                report("secret_like", file, number)
            if line.lstrip().startswith(("```", "~~~")):
                fenced = not fenced
                continue
            if fenced:
                continue
            header = HEADING.match(line)
            if file == 0 and header:
                section = header[1]
                sections.setdefault(section, [])
                continue
            if section and line.strip():
                sections[section].append(line)
            for link in LINK.findall(line):
                local = unquote(link.split("#", 1)[0]).removeprefix("./")
                if not local or "://" in local or local.startswith("/"):
                    continue
                directory = posixpath.dirname(origin_path)
                relative_to_note = file != 0 and local.split("/")[0] not in DIRECTORIES
                candidate = posixpath.normpath(posixpath.join(directory if relative_to_note else "", local))
                if candidate.split("/")[0] not in DIRECTORIES:
                    if local.split("/")[0] in DIRECTORIES or (file == 0 and ".." in Path(local).parts and not CANONICAL.fullmatch(link)):
                        report("broken_local_link", file, number)
                    continue
                target = root / candidate
                if any(p.is_symlink() for p in (target, *target.parents) if p != root and root in p.parents) or not target.is_file():
                    report("broken_local_link", file, number)
                    continue
                routes.setdefault(origin_path, set()).add(candidate)
                if file == 0 and candidate.startswith("references/") and not CONDITION.search(LINK.sub("", line)):
                    report("reference_condition", file, number)
            norm = NORM.match(line)
            if norm:
                statement = " ".join(norm[2].casefold().split())
                previous = seen_norms.setdefault(norm[1], statement)
                if previous != statement:
                    report("norm_conflict", file, number)
            if line.lstrip().startswith(("Не ", "Никогда ", "Запрещено ", "Обязательно ")) and not re.search(
                r"[:;]|\b(?:чтобы|поскольку|иначе|для)\b", line
            ):
                report("imperative_review", file, number, "WARN")
            # Compare prose only. Short local protections and shared links stay separate.
            if header or LINK.search(line) or line.lstrip().startswith(("<!--", "|")):
                continue
            words = re.findall(r"[^\W_]+", line.casefold())
            for offset in range(len(words) - 15):
                segment = tuple(words[offset:offset + 16])
                origin = seen_segments.setdefault(segment, file)
                if origin != file and (file, number) not in reported_duplicates:
                    report("potential_repeated_norm", file, number, "WARN")
                    reported_duplicates.add((file, number))

    for index, name in enumerate(SECTIONS, 1):
        if not sections.get(name):
            report(f"required_section_{index}")
    anchors = {
        link for line in sections.get("Каноническая норма", [])
        for link in LINK.findall(line) if CANONICAL.fullmatch(link)
    }
    if len(anchors) != 1:
        report("canonical_norm_link")
    reachable = {"SKILL.md"}
    pending = ["SKILL.md"]
    while pending:
        linked = routes.get(pending.pop(), set()) - reachable
        reachable.update(linked)
        pending.extend(linked)
    if references - reachable:
        report("orphan_reference")
    architect_problem = architect_finding(root)
    if architect_problem:
        report(architect_problem)
    return findings


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("skill_dir", type=Path)
    findings = lint(parser.parse_args().skill_dir.resolve())
    for level, code, file, line in findings:
        print(f"{level} {code} file_index={file} line={line}")
    return int(any(level == "ERROR" for level, *_ in findings))


if __name__ == "__main__":
    sys.exit(main())
