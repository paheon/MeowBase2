## Global Constraints

- Paths: `docs/user-guide/en/<Group>.md` and `docs/user-guide/zh-Hant/<Group>.md` (hyphenated `user-guide`).
- Languages: full English narrative; 正體中文 with English identifiers kept as auxiliary terms.
- Every guide MUST include sections in this order: Title (+ counterpart link), Design Philosophy, How it works & when to use, Usage, Examples, Common members (concise), Public API Reference, Config Reference.
- Public API Reference: **public** properties/methods only; signatures must match source.
- Config Reference: document dedicated config file keys completely; if none, state “no dedicated config” and note Core/caller options.
- Do not invent APIs. Prefer examples from `demo.php`.
- Do **not** commit unless the user explicitly asks to commit.
- Do not modify PHP application code for documentation-only work.

---
