<?php
require(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');
require_once($CFG->libdir . '/completionlib.php');

$id = required_param('id', PARAM_INT);

$cm = get_coursemodule_from_id('supermastermind', $id, 0, false, MUST_EXIST);
$course = $DB->get_record('course', ['id' => $cm->course], '*', MUST_EXIST);
$supermastermind = $DB->get_record('supermastermind', ['id' => $cm->instance], '*', MUST_EXIST);

require_login($course, true, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/supermastermind:view', $context);

supermastermind_view($supermastermind, $course, $cm, $context);
$completion = new completion_info($course);
$completion->set_module_viewed($cm);

$PAGE->set_url('/mod/supermastermind/view.php', ['id' => $cm->id]);
$PAGE->set_title(format_string($supermastermind->name));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->set_context($context);
$PAGE->set_activity_record($supermastermind);

$state = supermastermind_public_state_for_user($supermastermind, $USER->id);
$canviewreport = has_capability('mod/supermastermind:viewreport', $context);
$cansubmit = has_capability('mod/supermastermind:submit', $context);

echo $OUTPUT->header();
echo $OUTPUT->heading(format_string($supermastermind->name));
if (!empty($supermastermind->intro)) {
    echo $OUTPUT->box(format_module_intro('supermastermind', $supermastermind, $cm->id), 'generalbox', 'intro');
}

if ($canviewreport) {
    $tabs = [
        new tabobject('game', new moodle_url('/mod/supermastermind/view.php', ['id' => $cm->id]),
            get_string('tab_game', 'mod_supermastermind')),
        new tabobject('report', new moodle_url('/mod/supermastermind/report.php', ['id' => $cm->id]),
            get_string('tab_report', 'mod_supermastermind')),
    ];
    echo $OUTPUT->tabtree($tabs, 'game');
}

if (!$cansubmit) {
    echo $OUTPUT->notification(get_string('cannotplay', 'mod_supermastermind'), 'info');
    echo $OUTPUT->footer();
    exit;
}

$gameurl = new moodle_url('/mod/supermastermind/game/game.html', [
    'moodle' => 1,
    'cmid' => $cm->id,
]);
$iframesrc = $gameurl->out(false) . '#ns=' . (int)$cm->id . '-' . (int)$USER->id;

echo html_writer::start_div('supermastermind-wrapper');

echo html_writer::start_div('supermastermind-game');
echo html_writer::start_div('supermastermind-game-frame');
echo html_writer::tag('button',
    html_writer::tag('i', '', ['class' => 'icon fa fa-expand fa-fw', 'aria-hidden' => 'true']),
    [
        'type' => 'button',
        'class' => 'btn btn-secondary btn-sm supermastermind-fullscreen',
        'data-fullscreen-label' => get_string('fullscreen', 'mod_supermastermind'),
        'data-exit-fullscreen-label' => get_string('exitfullscreen', 'mod_supermastermind'),
        'aria-label' => get_string('fullscreen', 'mod_supermastermind'),
        'aria-pressed' => 'false',
        'title' => get_string('fullscreen', 'mod_supermastermind'),
    ]
);
echo html_writer::tag('iframe', '', [
    'id' => 'supermastermind-iframe',
    'src' => $iframesrc,
    'title' => format_string($supermastermind->name),
    'allow' => 'fullscreen',
]);
echo html_writer::end_div();
echo html_writer::end_div();

echo html_writer::start_div('supermastermind-sidebar');
echo html_writer::tag('h4', s(get_string('progress_title', 'mod_supermastermind')));
echo html_writer::div('', 'supermastermind-progress', [
    'data-enabled' => implode(',', $state['enabled']),
    'data-unlocked' => implode(',', $state['unlocked']),
]);

$bestlist = html_writer::start_div('supermastermind-best-list');
foreach (supermastermind_all_code_lengths() as $length) {
    $bestlist .= html_writer::div('', 'supermastermind-best', [
        'data-length' => $length,
    ]);
}
$bestlist .= html_writer::end_div();
echo $bestlist;
echo html_writer::end_div();

echo html_writer::end_div();

echo html_writer::tag('style',
    '.supermastermind-wrapper{display:grid;grid-template-columns:minmax(620px,1fr) minmax(240px,300px);gap:1rem;align-items:start;}'
    . '.supermastermind-game{min-width:0;}'
    . '.supermastermind-game-frame{background:#004A6E;border-radius:.5rem;overflow:hidden;position:relative;}'
    . '.supermastermind-game-frame iframe{width:100%;height:760px;border:0;display:block;background:#004A6E;}'
    . '.supermastermind-fullscreen{position:absolute;top:.75rem;right:.75rem;z-index:2;opacity:.9;}'
    . '.supermastermind-sidebar{padding:1rem;border:1px solid var(--border-color,#ddd);border-radius:.5rem;background:var(--bs-body-bg,#fff);}'
    . '.supermastermind-sidebar h4{font-size:1.2rem;margin:0 0 .75rem;}'
    . '.supermastermind-best-list{display:grid;gap:.5rem;margin:.5rem 0 0;}'
    . '.supermastermind-best{display:grid;grid-template-columns:2rem 1fr;gap:.15rem .65rem;align-items:center;padding:.45rem .5rem;border:1px solid var(--border-color,#ddd);border-radius:.4rem;line-height:1.25;}'
    . '.supermastermind-progress-length{grid-row:1 / span 2;display:inline-flex;align-items:center;justify-content:center;width:2rem;height:2rem;border-radius:999px;background:var(--bs-secondary-bg,#eef1f4);font-weight:700;}'
    . '.supermastermind-progress-status{font-weight:600;}'
    . '.supermastermind-progress-detail{font-size:.875rem;color:var(--bs-secondary-color,#5f6b76);}'
    . '.supermastermind-result-won{color:#198754;font-weight:800;font-size:1.1em;line-height:1;}'
    . '@media (max-width: 1000px){.supermastermind-wrapper{grid-template-columns:1fr;}.supermastermind-game{order:1;}.supermastermind-sidebar{order:2;}.supermastermind-game-frame iframe{height:min(760px,72vh);}}'
    . '.supermastermind-game-frame:fullscreen{width:100vw;height:100vh;background:#004A6E;border-radius:0;}'
    . '.supermastermind-game-frame:fullscreen iframe{width:100%!important;height:100%!important;}'
    . '.supermastermind-game-frame:-webkit-full-screen{width:100vw;height:100vh;background:#004A6E;border-radius:0;}'
    . '.supermastermind-game-frame:-webkit-full-screen iframe{width:100%!important;height:100%!important;}'
);

$initdata = [
    'cmid' => (int)$cm->id,
    'progressionMode' => $supermastermind->progressionmode,
    'enabled' => array_values($state['enabled']),
    'unlocked' => array_values($state['unlocked']),
    'best' => array_values($state['best']),
    'defaultLength' => SUPERMASTERMIND_DEFAULT_CODE_LENGTH,
    'strings' => [
        'locked' => get_string('locked', 'mod_supermastermind'),
        'available' => get_string('available', 'mod_supermastermind'),
        'won' => get_string('won', 'mod_supermastermind'),
        'lost' => get_string('lost', 'mod_supermastermind'),
        'guesses' => get_string('guesses_short', 'mod_supermastermind'),
        'solvedinprefix' => get_string('solved_in_prefix', 'mod_supermastermind'),
        'points' => get_string('points_short', 'mod_supermastermind'),
        'noattempt' => get_string('noattempt', 'mod_supermastermind'),
    ],
];

$PAGE->requires->js_call_amd('mod_supermastermind/bridge_v2', 'init', [$initdata]);
$PAGE->requires->js_call_amd('mod_supermastermind/fullscreen', 'init');

echo $OUTPUT->footer();
