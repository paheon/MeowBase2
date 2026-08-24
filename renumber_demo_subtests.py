#!/usr/bin/env python3
"""Renumber demo.php subtests to match guide index order."""

from __future__ import annotations

import re
from pathlib import Path

DEMO = Path(__file__).resolve().parent / "demo.php"

OLD_TO_NEW: dict[str, str] = {
    "0": "0",
    "1": "1",
    "2": "4",
    "3": "5",
    "4": "6",
    "5": "2",
    "6": "7",
    "7": "3",
    "8": "8",
    "9": "9",
    "10": "10",
    "11": "11",
    "12": "12",
    "13": "13",
    "14": "14",
    "15": "15",
    "16": "16",
    "17": "17",
    "18": "18",
    "18B": "19",
    "19": "20",
    "20": "21",
    "21": "22",
    "22": "23",
}


def remap_prefix(prefix: str) -> str:
    return OLD_TO_NEW.get(prefix, prefix)


def repl_prefix(match: re.Match[str]) -> str:
    return f"{match.group(1)}{remap_prefix(match.group(2))}{match.group(3)}"


def repl_test_word(match: re.Match[str]) -> str:
    return f"Test {remap_prefix(match.group(1))}"


def repl_tests_range(match: re.Match[str]) -> str:
    a = remap_prefix(match.group(1))
    b = remap_prefix(match.group(2))
    sep = match.group(3)
    return f"Tests {a}{sep}{b}"


def repl_tests_and(match: re.Match[str]) -> str:
    a = remap_prefix(match.group(1))
    b = remap_prefix(match.group(2))
    return f"Tests {a} and {b}"


def repl_subtest_word(match: re.Match[str]) -> str:
    return f"subtest {remap_prefix(match.group(1))}.{match.group(2)}"


def repl_test_style(match: re.Match[str]) -> str:
    return f"test {remap_prefix(match.group(1))} style"


def repl_demo_range(match: re.Match[str]) -> str:
    a = remap_prefix(match.group(1))
    b = remap_prefix(match.group(2))
    return f"{a}.{match.group(3)}{match.group(4)}{b}.{match.group(5)}"


def main() -> None:
    text = DEMO.read_text(encoding="utf-8")

    prefix_dot = re.compile(r"([\('\"])(18B|\d+)(\.\d+)")
    text = prefix_dot.sub(repl_prefix, text)

    text = re.sub(r"Tests (\d+|18B)([–-])(\d+|18B)", repl_tests_range, text)
    text = re.sub(r"Tests (\d+|18B) and (\d+|18B)", repl_tests_and, text)
    text = re.sub(r"Test (18B|\d+)", repl_test_word, text)
    text = re.sub(r"subtest (\d+|18B)\.(\d+)", repl_subtest_word, text)
    text = re.sub(r"test (\d+|18B) style", repl_test_style, text)

    # Ranges like 7.3–7.7 inside demo()/comments (after prefix_dot pass may already be done)
    text = re.sub(
        r"(?<!\d)(\d+|18B)\.(\d+)([–-])(\d+|18B)\.(\d+)",
        lambda m: (
            f"{remap_prefix(m.group(1))}.{m.group(2)}{m.group(3)}"
            f"{remap_prefix(m.group(4))}.{m.group(5)}"
        ),
        text,
    )

    DEMO.write_text(text, encoding="utf-8")
    print(f"Renumbered subtests in {DEMO}")

    titles = re.findall(r"subtestRun\('([^']+)'", text)
    prefixes = sorted({t.split(".", 1)[0] for t in titles}, key=lambda x: int(x) if x.isdigit() else 99)
    print("Subtest prefixes:", prefixes)


if __name__ == "__main__":
    main()
