## Shared verification checklist (use after every guide pair)

For each `en/X.md` and `zh-Hant/X.md`:

1. All 8 sections present (Config Reference last).
2. Top of file links to language counterpart (`../zh-Hant/X.md` or `../en/X.md`).
3. Every public member named in API tables exists in the mapped PHP sources for that group.
4. Config keys match the config PHP file(s), or “no dedicated config” is stated.
5. Example code uses real class/method names from this repo.
6. Chinese file has parallel headings; English class/method/config key names retained where useful.

---

## Shared skeleton (copy into every new guide)

English header pattern:

```markdown
# <Group> — <one-line summary>

[正體中文](../zh-Hant/<Group>.md)

## Design Philosophy

## How it works & when to use

## Usage

## Examples

## Common members (concise)

## Public API Reference

## Config Reference
```

Chinese header pattern:

```markdown
# <Group> — <一句總述>

[English](../en/<Group>.md)

## 設計理念 (Design Philosophy)

## 運作原理及應用場景 (How it works & when to use)

## 使用說明 (Usage)

## 應用例子 (Examples)

## 常用 members（精簡）

## Public API Reference

## Config Reference
```

---
