<?php
require(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');

$id = required_param('id', PARAM_INT);
$activeonly = optional_param('activeonly', 0, PARAM_BOOL);
$showguesses = optional_param('showguesses', 1, PARAM_BOOL);
$showpoints = optional_param('showpoints', 0, PARAM_BOOL);
$showtime = optional_param('showtime', 0, PARAM_BOOL);
$showresult = optional_param('showresult', 1, PARAM_BOOL);
$showdate = optional_param('showdate', 1, PARAM_BOOL);
$historyuserid = optional_param('historyuserid', 0, PARAM_INT);
$historylength = optional_param('historylength', 0, PARAM_INT);
$page = max(0, optional_param('page', 0, PARAM_INT));
$historypage = max(0, optional_param('historypage', 0, PARAM_INT));
$historyuserpage = max(0, optional_param('historyuserpage', 0, PARAM_INT));
$perpage = 50;

$cm = get_coursemodule_from_id('supermastermind', $id, 0, false, MUST_EXIST);
$course = $DB->get_record('course', ['id' => $cm->course], '*', MUST_EXIST);
$supermastermind = $DB->get_record('supermastermind', ['id' => $cm->instance], '*', MUST_EXIST);

require_login($course, true, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/supermastermind:viewreport', $context);

$baseparams = [
    'id' => $cm->id,
    'activeonly' => $activeonly ? 1 : 0,
    'showguesses' => $showguesses ? 1 : 0,
    'showpoints' => $showpoints ? 1 : 0,
    'showtime' => $showtime ? 1 : 0,
    'showresult' => $showresult ? 1 : 0,
    'showdate' => $showdate ? 1 : 0,
    'historyuserid' => $historyuserid,
    'historylength' => $historylength,
    'page' => $page,
    'historypage' => $historypage,
    'historyuserpage' => $historyuserpage,
];
$PAGE->set_url('/mod/supermastermind/report.php', $baseparams);
$PAGE->set_title(format_string($supermastermind->name) . ' - ' . get_string('report_title', 'mod_supermastermind'));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->set_context($context);

$usercount = \mod_supermastermind\local\report_repository::count_participants(
    $context,
    $supermastermind->id,
    (bool)$activeonly
);
$users = \mod_supermastermind\local\report_repository::get_participants(
    $context,
    $supermastermind->id,
    (bool)$activeonly,
    $page * $perpage,
    $perpage
);
$historyselectorcount = $usercount;
$historyselectorusers = \mod_supermastermind\local\report_repository::get_participants(
    $context,
    $supermastermind->id,
    (bool)$activeonly,
    $historyuserpage * $perpage,
    $perpage,
    'u.id, u.firstname, u.lastname'
);

$activityrows = [];
if ($users) {
    [$activityusersql, $activityuserparams] = $DB->get_in_or_equal(
        array_keys($users),
        SQL_PARAMS_NAMED,
        'activityuser'
    );
    $activityrows = $DB->get_records_sql(
        "SELECT userid, MAX(timecompleted) AS lastactivity
           FROM {supermastermind_attempts}
          WHERE supermastermindid = :activitysmmid
            AND userid {$activityusersql}
       GROUP BY userid",
        array_merge(['activitysmmid' => $supermastermind->id], $activityuserparams)
    );
}

$progress = [];
$bestsolves = [];
if ($users) {
    list($pageusersql, $pageuserparams) = $DB->get_in_or_equal(array_keys($users), SQL_PARAMS_NAMED, 'pu');
    $rankparams = array_merge(['ranksmmid' => $supermastermind->id], $pageuserparams);
    $rankedprogress = $DB->get_records_sql(
        "SELECT ranked.id, ranked.userid, ranked.codelength, ranked.won, ranked.guesses,
                ranked.points, ranked.timems, ranked.timetext, ranked.timecompleted
           FROM (
                 SELECT sa.id, sa.userid, sa.codelength, sa.won, sa.guesses, sa.points,
                        sa.timems, sa.timetext, sa.timecompleted,
                        ROW_NUMBER() OVER (
                            PARTITION BY sa.userid, sa.codelength
                            ORDER BY sa.won DESC, sa.points DESC, sa.guesses ASC,
                                     sa.timems ASC, sa.timecompleted DESC, sa.id DESC
                        ) AS smmrank
                   FROM {supermastermind_attempts} sa
                  WHERE sa.supermastermindid = :ranksmmid
                    AND sa.userid {$pageusersql}
                ) ranked
          WHERE ranked.smmrank = 1",
        $rankparams
    );
    foreach ($rankedprogress as $attempt) {
        $progress[$attempt->userid][(int)$attempt->codelength] = $attempt;
    }

    $bestrows = $DB->get_records_sql(
        "SELECT sa.id, sa.userid, sa.codelength, sa.won, sa.guesses,
                sa.points, sa.timems, sa.timetext, sa.helped,
                sa.performancesummary, sa.gamesummary, sa.timecompleted
           FROM (
                 SELECT candidate.id,
                        ROW_NUMBER() OVER (
                            PARTITION BY candidate.userid
                            ORDER BY candidate.won DESC, candidate.points DESC, candidate.codelength DESC,
                                     candidate.guesses ASC, candidate.timems ASC,
                                     candidate.timecompleted DESC, candidate.id DESC
                        ) AS smmrank
                   FROM {supermastermind_attempts} candidate
                  WHERE candidate.supermastermindid = :ranksmmid
                    AND candidate.userid {$pageusersql}
                ) ranked
           JOIN {supermastermind_attempts} sa ON sa.id = ranked.id
          WHERE ranked.smmrank = 1",
        $rankparams
    );
    foreach ($bestrows as $attempt) {
        $bestsolves[$attempt->userid] = $attempt;
    }
}

echo $OUTPUT->header();
echo $OUTPUT->heading(format_string($supermastermind->name) . ' - ' . get_string('report_title', 'mod_supermastermind'));

$tabs = [
    new tabobject('game', new moodle_url('/mod/supermastermind/view.php', ['id' => $cm->id]),
        get_string('tab_game', 'mod_supermastermind')),
    new tabobject('report', new moodle_url('/mod/supermastermind/report.php', ['id' => $cm->id]),
        get_string('tab_report', 'mod_supermastermind')),
];
echo $OUTPUT->tabtree($tabs, 'report');
echo html_writer::tag('style',
    '.supermastermind-result-won{color:#198754;font-weight:800;font-size:1.2em;line-height:1;}'
    . '.supermastermind-game-state{max-width:100%;overflow-x:auto;font-size:16px;line-height:1.35;}'
    . '.supermastermind-game-state-title{font-weight:700;margin:.35rem 0 .25rem;}'
    . '.supermastermind-solution-row{display:flex;align-items:center;gap:12px;margin:6px 0 12px;white-space:nowrap;}'
    . '.supermastermind-code{display:inline-flex;align-items:center;gap:3px;white-space:nowrap;flex-wrap:nowrap;}'
    . '.supermastermind-code-chip{display:inline-flex;align-items:center;justify-content:center;flex:0 0 auto;width:34px;height:28px;margin:0;border-radius:7px;font-size:18px;line-height:1;font-weight:700;border:1px solid rgba(0,0,0,.25);}'
    . '.supermastermind-state-table{width:auto;margin:6px 0 8px;table-layout:auto;}'
    . '.supermastermind-state-table td,.supermastermind-state-table th{padding:8px 10px;vertical-align:middle;font-size:16px;line-height:1.35;}'
    . '.supermastermind-state-table td:nth-child(1){white-space:nowrap;width:64px;}'
    . '.supermastermind-state-table td:nth-child(2),.supermastermind-state-table th:nth-child(2){white-space:nowrap;min-width:268px;}'
    . '.supermastermind-state-table td:nth-child(3),.supermastermind-state-table th:nth-child(3){white-space:nowrap;min-width:104px;}'
    . '.supermastermind-mark{display:inline-flex;align-items:center;gap:3px;white-space:nowrap;}'
    . '.supermastermind-peg{display:inline-block;width:11px;height:11px;border-radius:50%;border:1px solid #555;flex:0 0 auto;}'
    . '.supermastermind-peg-black{background:#111;}'
    . '.supermastermind-peg-white{background:#fff;}'
    . '.supermastermind-mark-text{margin-left:.25rem;color:#555;}'
    . '.supermastermind-raw-detail summary{font-weight:600;margin-top:.4rem;}'
    . '.supermastermind-raw-detail pre{white-space:pre-wrap;max-width:42rem;margin:.35rem 0 0;}'
);

function supermastermind_report_url($params, $overrides) {
    return new moodle_url('/mod/supermastermind/report.php', array_merge($params, $overrides));
}

$controls = [];
$controls[] = html_writer::link(supermastermind_report_url($baseparams, ['activeonly' => 0, 'page' => 0]),
    get_string('report_filter_all', 'mod_supermastermind'),
    ['class' => 'btn ' . ($activeonly ? 'btn-secondary' : 'btn-primary')]);
$controls[] = html_writer::link(supermastermind_report_url($baseparams, ['activeonly' => 1, 'page' => 0]),
    get_string('report_filter_active', 'mod_supermastermind'),
    ['class' => 'btn ' . ($activeonly ? 'btn-primary' : 'btn-secondary')]);
foreach ([
    'showguesses' => 'report_toggle_guesses',
    'showpoints' => 'report_toggle_points',
    'showtime' => 'report_toggle_time',
    'showresult' => 'report_toggle_result',
    'showdate' => 'report_toggle_date',
] as $param => $stringkey) {
    $enabled = !empty($baseparams[$param]);
    $controls[] = html_writer::link(supermastermind_report_url($baseparams, [$param => $enabled ? 0 : 1]),
        get_string($stringkey, 'mod_supermastermind'),
        ['class' => 'btn ' . ($enabled ? 'btn-primary' : 'btn-secondary')]);
}
echo html_writer::div(implode(' ', $controls), 'supermastermind-report-controls', ['style' => 'margin:0 0 1rem;']);
echo $OUTPUT->paging_bar($usercount, $page, $perpage,
    new moodle_url('/mod/supermastermind/report.php', $baseparams), 'page');

if (!$users) {
    echo $OUTPUT->notification(get_string($activeonly ? 'report_no_active_progress' : 'report_no_progress', 'mod_supermastermind'), 'info');
} else {
    $gridtable = new html_table();
    $gridtable->attributes['class'] = 'generaltable';
    $head = [get_string('report_student', 'mod_supermastermind')];
    foreach (supermastermind_all_code_lengths() as $length) {
        $head[] = get_string('report_length', 'mod_supermastermind', $length);
    }
    $head[] = get_string('report_lastactivity', 'mod_supermastermind');
    $gridtable->head = $head;

    foreach ($users as $user) {
        $historyurl = supermastermind_report_url($baseparams, [
            'historyuserid' => $user->id,
            'historypage' => 0,
        ]);
        $row = [html_writer::link($historyurl, fullname($user))];
        $userprogress = isset($progress[$user->id]) ? $progress[$user->id] : [];
        foreach (supermastermind_all_code_lengths() as $length) {
            if (!isset($userprogress[$length])) {
                $row[] = html_writer::tag('span', '-', ['style' => 'color:#999;']);
                continue;
            }
            $attempt = $userprogress[$length];
            $parts = [];
            if ($showresult) {
                $parts[] = supermastermind_result_display((bool)$attempt->won);
            }
            if ($showguesses) {
                $parts[] = get_string('report_guesses_value', 'mod_supermastermind', (int)$attempt->guesses);
            }
            if ($showpoints) {
                $parts[] = get_string('report_points_value', 'mod_supermastermind', round((float)$attempt->points, 1));
            }
            if ($showtime) {
                $parts[] = s($attempt->timetext ?: supermastermind_format_duration((int)$attempt->timems));
            }
            $row[] = implode('<br>', $parts);
        }
        $row[] = isset($activityrows[$user->id]) ? userdate($activityrows[$user->id]->lastactivity) : '-';
        $gridtable->data[] = $row;
    }
    echo html_writer::table($gridtable);
}

echo html_writer::tag('h4', s(get_string('bestsolve_title', 'mod_supermastermind')), ['style' => 'margin-top:1.5rem;']);
if (!$bestsolves) {
    echo $OUTPUT->notification(get_string('bestsolve_no_attempts', 'mod_supermastermind'), 'info');
} else {
    $besttable = new html_table();
    $besttable->attributes['class'] = 'generaltable';
    $besttable->head = [
        get_string('report_student', 'mod_supermastermind'),
        get_string('history_length', 'mod_supermastermind'),
    ];
    if ($showresult) {
        $besttable->head[] = get_string('history_result', 'mod_supermastermind');
    }
    if ($showguesses) {
        $besttable->head[] = get_string('history_guesses', 'mod_supermastermind');
    }
    if ($showpoints) {
        $besttable->head[] = get_string('history_points', 'mod_supermastermind');
    }
    if ($showtime) {
        $besttable->head[] = get_string('history_time', 'mod_supermastermind');
    }
    if ($showdate) {
        $besttable->head[] = get_string('history_date', 'mod_supermastermind');
    }
    $besttable->head[] = get_string('history_details', 'mod_supermastermind');

    uasort($bestsolves, function($a, $b) use ($users) {
        $namea = isset($users[$a->userid]) ? fullname($users[$a->userid]) : '';
        $nameb = isset($users[$b->userid]) ? fullname($users[$b->userid]) : '';
        return strcasecmp($namea, $nameb);
    });

    foreach ($bestsolves as $attempt) {
        $user = $users[$attempt->userid];
        $row = [fullname($user), (int)$attempt->codelength];
        if ($showresult) {
            $row[] = supermastermind_result_display((bool)$attempt->won) . ((int)$attempt->helped ? ' *' : '');
        }
        if ($showguesses) {
            $row[] = (int)$attempt->guesses;
        }
        if ($showpoints) {
            $row[] = round((float)$attempt->points, 2);
        }
        if ($showtime) {
            $row[] = s($attempt->timetext ?: supermastermind_format_duration((int)$attempt->timems));
        }
        if ($showdate) {
            $row[] = userdate($attempt->timecompleted);
        }
        $details = html_writer::tag('summary', s(get_string('history_details', 'mod_supermastermind')))
            . supermastermind_render_game_state($attempt);
        $row[] = html_writer::tag('details', $details);
        $besttable->data[] = $row;
    }
    echo html_writer::table($besttable);
}

echo html_writer::tag('h4', s(get_string('history_title', 'mod_supermastermind')), ['style' => 'margin-top:1.5rem;']);

$filterform = html_writer::start_tag('form', ['method' => 'get', 'class' => 'form-inline', 'style' => 'margin-bottom:1rem;']);
$filterform .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'id', 'value' => $cm->id]);
foreach (['activeonly', 'showguesses', 'showpoints', 'showtime', 'showresult', 'showdate'] as $param) {
    $filterform .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => $param, 'value' => $baseparams[$param]]);
}
$filterform .= html_writer::empty_tag('input', [
    'type' => 'hidden', 'name' => 'historyuserpage', 'value' => $historyuserpage,
]);
$useroptions = [0 => get_string('history_all_students', 'mod_supermastermind')];
foreach ($historyselectorusers as $user) {
    $useroptions[$user->id] = fullname($user);
}
if ($historyuserid && !isset($useroptions[$historyuserid])) {
    $selectedhistoryuser = \mod_supermastermind\local\report_repository::get_participant(
        $context,
        $supermastermind->id,
        (bool)$activeonly,
        $historyuserid
    );
    if ($selectedhistoryuser) {
        $useroptions[$selectedhistoryuser->id] = fullname($selectedhistoryuser);
    } else {
        $historyuserid = 0;
        $baseparams['historyuserid'] = 0;
    }
}
$lengthoptions = [0 => get_string('history_all_lengths', 'mod_supermastermind')];
foreach (supermastermind_all_code_lengths() as $length) {
    $lengthoptions[$length] = (string)$length;
}
$filterform .= html_writer::select($useroptions, 'historyuserid', $historyuserid, false, ['class' => 'custom-select']);
$filterform .= ' ';
$filterform .= html_writer::select($lengthoptions, 'historylength', $historylength, false, ['class' => 'custom-select']);
$filterform .= ' ' . html_writer::empty_tag('input', ['type' => 'submit', 'class' => 'btn btn-secondary', 'value' => get_string('filter')]);
$filterform .= html_writer::end_tag('form');
echo $filterform;
echo $OUTPUT->paging_bar($historyselectorcount, $historyuserpage, $perpage,
    new moodle_url('/mod/supermastermind/report.php', $baseparams), 'historyuserpage');

$historyconditions = ['supermastermindid = :historysmmid'];
$historyparams = ['historysmmid' => $supermastermind->id];
if ($historyuserid) {
    $historyconditions[] = 'userid = :historyuserid';
    $historyparams['historyuserid'] = $historyuserid;
}
if ($historylength) {
    $historyconditions[] = 'codelength = :historylength';
    $historyparams['historylength'] = $historylength;
}
$historyselect = implode(' AND ', $historyconditions);
$historycount = $DB->count_records_select('supermastermind_attempts', $historyselect, $historyparams);
$history = $DB->get_records_select('supermastermind_attempts', $historyselect, $historyparams,
    'timecompleted DESC, id DESC',
    'id, userid, codelength, won, guesses, points, timems, timetext, helped, performancesummary, gamesummary, timecompleted',
    $historypage * $perpage, $perpage);

$historyusers = \mod_supermastermind\local\report_repository::get_history_users(
    array_map(static function($attempt) {
        return (int)$attempt->userid;
    }, $history)
);

echo $OUTPUT->paging_bar($historycount, $historypage, $perpage,
    new moodle_url('/mod/supermastermind/report.php', $baseparams), 'historypage');

if (!$history) {
    echo $OUTPUT->notification(get_string('history_no_attempts', 'mod_supermastermind'), 'info');
} else {
    $historytable = new html_table();
    $historytable->attributes['class'] = 'generaltable';
    $historytable->head = [
        get_string('report_student', 'mod_supermastermind'),
        get_string('history_length', 'mod_supermastermind'),
    ];
    if ($showresult) {
        $historytable->head[] = get_string('history_result', 'mod_supermastermind');
    }
    if ($showguesses) {
        $historytable->head[] = get_string('history_guesses', 'mod_supermastermind');
    }
    if ($showpoints) {
        $historytable->head[] = get_string('history_points', 'mod_supermastermind');
    }
    if ($showtime) {
        $historytable->head[] = get_string('history_time', 'mod_supermastermind');
    }
    if ($showdate) {
        $historytable->head[] = get_string('history_date', 'mod_supermastermind');
    }
    $historytable->head[] = get_string('history_details', 'mod_supermastermind');

    foreach ($history as $attempt) {
        $user = isset($historyusers[$attempt->userid]) ? $historyusers[$attempt->userid] : null;
        $row = [$user ? fullname($user) : get_string('unknownuser'), (int)$attempt->codelength];
        if ($showresult) {
            $row[] = supermastermind_result_display((bool)$attempt->won) . ((int)$attempt->helped ? ' *' : '');
        }
        if ($showguesses) {
            $row[] = (int)$attempt->guesses;
        }
        if ($showpoints) {
            $row[] = round((float)$attempt->points, 2);
        }
        if ($showtime) {
            $row[] = s($attempt->timetext ?: supermastermind_format_duration((int)$attempt->timems));
        }
        if ($showdate) {
            $row[] = userdate($attempt->timecompleted);
        }
        $details = html_writer::tag('summary', s(get_string('history_details', 'mod_supermastermind')))
            . supermastermind_render_game_state($attempt);
        $row[] = html_writer::tag('details', $details);
        $historytable->data[] = $row;
    }
    echo html_writer::table($historytable);
    echo $OUTPUT->paging_bar($historycount, $historypage, $perpage,
        new moodle_url('/mod/supermastermind/report.php', $baseparams), 'historypage');
}

echo $OUTPUT->footer();

function supermastermind_report_attempt_is_better($candidate, $current) {
    foreach ([
        [(int)$candidate->won, (int)$current->won, 1],
        [(float)$candidate->points, (float)$current->points, 1],
        [(int)$candidate->codelength, (int)$current->codelength, 1],
        [(int)$candidate->guesses, (int)$current->guesses, -1],
        [(int)$candidate->timems, (int)$current->timems, -1],
        [(int)$candidate->timecompleted, (int)$current->timecompleted, 1],
    ] as $comparison) {
        [$candidatevalue, $currentvalue, $direction] = $comparison;
        if ($candidatevalue == $currentvalue) {
            continue;
        }
        return $direction > 0 ? $candidatevalue > $currentvalue : $candidatevalue < $currentvalue;
    }
    return false;
}

function supermastermind_render_game_state($attempt) {
    $summaryraw = trim((string)$attempt->gamesummary);
    $perfraw = trim((string)$attempt->performancesummary);
    $summary = json_decode($summaryraw);
    $hasstate = is_object($summary) && isset($summary->attempts) && is_array($summary->attempts);

    if (!$hasstate) {
        return html_writer::tag('pre', s(trim($summaryraw . "\n" . $perfraw)), [
            'style' => 'white-space:pre-wrap;max-width:42rem;',
        ]);
    }

    $html = html_writer::start_div('supermastermind-game-state');
    $html .= html_writer::div('Game state', 'supermastermind-game-state-title');

    if (!empty($summary->secret)) {
        $html .= html_writer::div(
            html_writer::tag('strong', 'Solution')
            . html_writer::span(supermastermind_render_code_chips($summary->secret), 'supermastermind-code'),
            'supermastermind-solution-row'
        );
    }

    $table = new html_table();
    $table->attributes['class'] = 'generaltable supermastermind-state-table';
    $table->head = ['Guess', 'Code', 'Result'];
    $attemptrows = array_reverse(array_values($summary->attempts));
    $attemptcount = count($attemptrows);
    foreach ($attemptrows as $idx => $row) {
        if (!is_object($row)) {
            continue;
        }
        $attemptnumber = isset($row->attempt) ? (int)$row->attempt : $attemptcount - $idx;
        $code = property_exists($row, 'code') ? $row->code : '';
        $mark = property_exists($row, 'mark') ? $row->mark : '';
        $table->data[] = [
            'In ' . $attemptnumber,
            supermastermind_render_code_chips($code),
            supermastermind_render_mark($mark),
        ];
    }
    $html .= html_writer::table($table);

    $raw = trim($summaryraw . "\n" . $perfraw);
    if ($raw !== '') {
        $html .= html_writer::tag('details',
            html_writer::tag('summary', 'Raw saved data')
            . html_writer::tag('pre', s($raw)),
            ['class' => 'supermastermind-raw-detail']
        );
    }

    $html .= html_writer::end_div();
    return $html;
}

function supermastermind_render_code_chips($value) {
    $code = supermastermind_parse_report_code($value);
    if (!$code) {
        return html_writer::span('-', 'text-muted');
    }

    $palette = [
        1 => ['#0000A8', '#FFFFFF'],
        2 => ['#008200', '#FFFFFF'],
        3 => ['#F00000', '#FFFFFF'],
        4 => ['#FF7700', '#FFFFFF'],
        5 => ['#954400', '#FFFFFF'],
        6 => ['#000000', '#FFFFFF'],
        7 => ['#F0F0F0', '#000000'],
        8 => ['#EAEA00', '#000000'],
        9 => ['#C900A1', '#FFFFFF'],
        10 => ['#2DB7E5', '#FFFFFF'],
    ];

    $chips = '';
    foreach ($code as $color) {
        $style = '';
        if (isset($palette[$color])) {
            $style = 'background-color:' . $palette[$color][0] . ';color:' . $palette[$color][1] . ';';
        }
        $chips .= html_writer::span((string)$color, 'supermastermind-code-chip', ['style' => $style]);
    }
    return $chips;
}

function supermastermind_parse_report_code($value) {
    if (is_array($value)) {
        $parts = $value;
    } else {
        preg_match_all('/\d+/', (string)$value, $matches);
        $parts = $matches[0];
    }
    $code = [];
    foreach ($parts as $part) {
        $color = (int)$part;
        if ($color > 0) {
            $code[] = $color;
        }
    }
    return $code;
}

function supermastermind_render_mark($mark) {
    $mark = trim((string)$mark);
    if (!preg_match('/^(\d+)B(\d+)W$/', $mark, $matches)) {
        return s($mark);
    }
    $black = (int)$matches[1];
    $white = (int)$matches[2];
    $html = '';
    for ($i = 0; $i < $black; $i++) {
        $html .= html_writer::span('', 'supermastermind-peg supermastermind-peg-black');
    }
    for ($i = 0; $i < $white; $i++) {
        $html .= html_writer::span('', 'supermastermind-peg supermastermind-peg-white');
    }
    $html .= html_writer::span($black . 'B ' . $white . 'W', 'supermastermind-mark-text');
    return html_writer::span($html, 'supermastermind-mark', [
        'aria-label' => $black . ' black, ' . $white . ' white',
    ]);
}

function supermastermind_result_display($won) {
    if ($won) {
        return html_writer::span('✓', 'supermastermind-result-won', [
            'aria-label' => get_string('won', 'mod_supermastermind'),
            'title' => get_string('won', 'mod_supermastermind'),
        ]);
    }
    return html_writer::tag('strong', get_string('lost', 'mod_supermastermind'));
}
