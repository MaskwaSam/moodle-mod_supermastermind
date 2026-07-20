# License map

This repository contains material under different licenses. It is not licensed
as one unrestricted open-source work.

## GPL-3.0-or-later Moodle code

Except for the paths listed below, the Moodle plugin code and documentation are
licensed under the GNU General Public License, version 3 or later. This includes
the original Moodle integration files `game/moodle-integration.js` and
`game/moodle-recovery-store.js`. The GPL version 3 text is in [COPYING](COPYING).

## CC BY-NC 4.0 embedded game

The following paths are derived from the upstream
[`supermastermind/playonline`](https://github.com/supermastermind/playonline)
game and remain licensed under the Creative Commons
Attribution-NonCommercial 4.0 International license:

- `game/GameSolver.js`
- `game/SuperMasterMind.js`
- `game/SuperMasterMind.js.gz`
- `game/game.html`
- `game/img/`

The upstream license notice is reproduced in
[`LICENSES/CC-BY-NC-4.0.md`](LICENSES/CC-BY-NC-4.0.md), and the legal terms are
available at <https://creativecommons.org/licenses/by-nc/4.0/legalcode>.
Redistribution must preserve attribution, link to the license, identify changes,
and remain noncommercial unless the upstream licensor grants additional rights.

## Bundled libraries

Files under `game/lib/` retain their own licenses:

- jQuery 3.7.1: MIT
- pako 2.1.0: MIT and Zlib
- tingle: MIT

Their license texts are included under `LICENSES/`. See
[THIRD_PARTY_NOTICES.md](THIRD_PARTY_NOTICES.md) for sources and attribution.
