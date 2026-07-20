# Super Master Mind for Moodle

`mod_supermastermind` embeds a code-breaking game in Moodle and adds secure
attempt persistence, grading, reporting, backup/restore, privacy support,
scheduled token cleanup, keyboard/mobile accessibility, and failure recovery.

- Component: `mod_supermastermind`
- Moodle plugin version: `2026071703`
- Release: `0.2.8`
- Maturity: alpha
- Tested with Moodle 5.2.1

## Important license boundary

This is a mixed-license, noncommercial package. The Moodle wrapper and original
integration code are GPL-3.0-or-later, while the embedded Super Master Mind game
is derived from `supermastermind/playonline` and remains under CC BY-NC 4.0.
The game portion may not be used commercially without separate permission from
its upstream licensor. See [LICENSE.md](LICENSE.md) and
[THIRD_PARTY_NOTICES.md](THIRD_PARTY_NOTICES.md) before redistributing it.

## Install

1. Build or download a ZIP whose single top-level folder is
   `supermastermind/`.
2. Install it through Moodle's plugin installer, or place the folder at
   `mod/supermastermind`.
3. Run Moodle's upgrade process and purge caches.

The committed source is the plugin root; it can be packaged directly with a
`supermastermind/` archive root.

## Focused checks

```bash
find . -name '*.php' -exec php -l '{}' \;
xmllint --noout db/install.xml
node --check game/SuperMasterMind.js
node --check game/moodle-integration.js
node --check amd/src/bridge_v2.js
gzip -t game/SuperMasterMind.js.gz
node --test tests/protocol_contract.test.mjs tests/recovery_store.test.mjs
```

The operational Moodle browser, privacy, backup/restore, race, and schema test
harnesses are intentionally maintained outside this public source repository.
