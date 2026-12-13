# Super Mastermind on Moodle 5.3

The game loaded in a learner session. The grade and recovery checks passed, including a separate course archive round trip.

## Tested package

The audit used `mod_supermastermind 2026090706` on Moodle 5.3.2, PHP 8.3 and PostgreSQL 17 in isolated courses with synthetic accounts. The repository’s `main` branch at `962f047` reports `2026071703`. The runtime results apply to the newer audited package.

## Findings

- 25 of 25 bundled PHPUnit cases passed. The suite recorded 189 assertions.
- Five JavaScript checks passed across the protocol, fullscreen lifecycle and recovery store suites.
- Two extra backup and restore cases checked wins, losses and grades, including a restore without student work.
- The embedded board initialized in the browser. These results do not cover a full interactively played win or loss.

## Reproduction check

Start a three-position game, record a normal result and then a loss. Reload between turns in a second game, open the teacher report and compare the grade with the stored attempts.

## Acceptance checklist

- [ ] Compare the maintained source with the audited package and preserve local changes before building an update.
- [ ] Verify a complete win, loss and interrupted game through the learner interface.
- [ ] Check that hints, elapsed time and a repeated submission cannot inflate the grade.
- [ ] Verify saved work after an independent restore and repeat the fullscreen and resume checks on a touch device.
- [ ] Record the tested release number and repeat these checks against its packaged ZIP.
