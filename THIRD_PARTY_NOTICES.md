# Third-party notices and change record

## Super Master Mind game

- Upstream project: <https://github.com/supermastermind/playonline>
- Upstream site: <https://supermastermind.github.io/playonline/>
- License: Creative Commons Attribution-NonCommercial 4.0 International
- Local license copy: `LICENSES/CC-BY-NC-4.0.md`

This Moodle distribution modifies the upstream game to run inside a Moodle
activity iframe and communicate with a Moodle host bridge. Changes include
Moodle attempt/token integration, persistence and retry behavior, guarded code
length changes, accessible status/history output, keyboard/mobile controls, and
generated compressed assets. The original game authors do not endorse this
Moodle adaptation.

The upstream game contains telemetry, IP lookup, geolocation, and hosted form
services. This Moodle adaptation removes their service URLs and identifiers and
sets `externalDataServicesEnabled` to `false`; the packaged Moodle game does not
use those upstream services.

## jQuery

- Project: <https://github.com/jquery/jquery>
- Bundled file: `game/lib/jquery-3.7.1.min.js`
- License: MIT
- License copy: `LICENSES/jquery-MIT.txt`

## pako

- Project: <https://github.com/nodeca/pako>
- Bundled file: `game/lib/pako_inflate-2.1.0.min.js`
- License: MIT and Zlib
- License copy: `LICENSES/pako-MIT-Zlib.txt`

## tingle

- Project: <https://github.com/robinparisi/tingle>
- Bundled files: `game/lib/tingle-master/dist/tingle.min.js` and
  `game/lib/tingle-master/dist/tingle.min.css`
- License: MIT
- License copy: `LICENSES/tingle-MIT.txt`
