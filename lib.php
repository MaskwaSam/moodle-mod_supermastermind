<?php
defined('MOODLE_INTERNAL') || die();

const SUPERMASTERMIND_DEFAULT_CODE_LENGTH = 3;

function supermastermind_all_code_lengths() {
    return [3, 4, 5, 6, 7];
}

function supermastermind_supports($feature) {
    switch ($feature) {
        case FEATURE_MOD_INTRO:               return true;
        case FEATURE_BACKUP_MOODLE2:          return true;
        case FEATURE_GRADE_HAS_GRADE:         return true;
        case FEATURE_GROUPS:                  return false;
        case FEATURE_GROUPINGS:               return false;
        case FEATURE_COMPLETION_TRACKS_VIEWS: return true;
        case FEATURE_SHOW_DESCRIPTION:        return true;
        case FEATURE_MOD_PURPOSE:             return defined('MOD_PURPOSE_INTERACTIVECONTENT')
            ? MOD_PURPOSE_INTERACTIVECONTENT : null;
        default:                              return null;
    }
}

function supermastermind_is_branded(): bool {
    return true;
}

function supermastermind_cm_info_dynamic(cm_info $cm) {
    $cm->set_icon_url(new moodle_url('/mod/supermastermind/pix/icon.svg'));
}

function supermastermind_parse_code_lengths($raw) {
    $lengths = [];
    foreach (explode(',', (string)$raw) as $part) {
        $length = (int)trim($part);
        if (in_array($length, supermastermind_all_code_lengths(), true)) {
            $lengths[$length] = $length;
        }
    }
    if (!$lengths) {
        $lengths[SUPERMASTERMIND_DEFAULT_CODE_LENGTH] = SUPERMASTERMIND_DEFAULT_CODE_LENGTH;
    }
    // The Moodle launch always starts at 3, so keep the starter game available.
    $lengths[SUPERMASTERMIND_DEFAULT_CODE_LENGTH] = SUPERMASTERMIND_DEFAULT_CODE_LENGTH;
    sort($lengths, SORT_NUMERIC);
    return $lengths;
}

function supermastermind_prepare_settings(stdClass $data) {
    $lengths = [];
    foreach (supermastermind_all_code_lengths() as $length) {
        $field = 'codelength' . $length;
        if (!empty($data->{$field})) {
            $lengths[] = $length;
        }
        unset($data->{$field});
    }
    if (!$lengths) {
        $lengths = supermastermind_all_code_lengths();
    }
    $lengths[] = SUPERMASTERMIND_DEFAULT_CODE_LENGTH;
    $lengths = array_values(array_unique($lengths));
    sort($lengths, SORT_NUMERIC);
    $data->codelengths = implode(',', $lengths);

    if (empty($data->progressionmode) || !in_array($data->progressionmode, ['defaultonly', 'sequential', 'locked'], true)) {
        $data->progressionmode = 'sequential';
    }
    if (!empty($data->grademode) && $data->grademode === 'bestpoints') {
        $data->grademode = 'selectedlengths';
    }
    if (empty($data->grademode) || !in_array($data->grademode, ['none', 'selectedlengths'], true)) {
        $data->grademode = 'none';
    }
    if (empty($data->grademax) || (int)$data->grademax <= 0) {
        $data->grademax = 100;
    }
    return $data;
}

function supermastermind_effective_lengths($supermastermind) {
    if (!empty($supermastermind->progressionmode) && $supermastermind->progressionmode === 'defaultonly') {
        return [SUPERMASTERMIND_DEFAULT_CODE_LENGTH];
    }
    return supermastermind_parse_code_lengths(isset($supermastermind->codelengths) ? $supermastermind->codelengths : '');
}

function supermastermind_max_attempts_for_length($length) {
    switch ((int)$length) {
        case 3:
        case 4:
            return 8;
        case 5:
            return 12;
        case 6:
            return 13;
        case 7:
            return 14;
        default:
            throw new invalid_parameter_exception('invalid code length');
    }
}

function supermastermind_colors_for_length($length) {
    switch ((int)$length) {
        case 3:
            return 5;
        case 4:
            return 6;
        case 5:
            return 8;
        case 6:
            return 9;
        case 7:
            return 10;
        default:
            throw new invalid_parameter_exception('invalid code length');
    }
}

function supermastermind_calculate_points($length, $won, $guesses, $timems, $helped) {
    $length = (int)$length;
    $guesses = (int)$guesses;
    $timems = max(0, (int)$timems);
    if (!$won) {
        return 0.0;
    }

    switch ($length) {
        case 3:
            $bestattempts = 3;
            $maxtime = ($guesses <= $bestattempts) ? 8 : 10;
            $attempttime = 20;
            $factor = 0.20;
            break;
        case 4:
            $bestattempts = 4;
            $maxtime = ($guesses <= $bestattempts) ? 15 : 25;
            $attempttime = 65;
            $factor = 0.50;
            break;
        case 5:
            $bestattempts = 5;
            $maxtime = 40;
            $attempttime = 140;
            $factor = 1.0;
            break;
        case 6:
            $bestattempts = 6;
            $maxtime = 60;
            $attempttime = 240;
            $factor = 1.5;
            break;
        case 7:
            $bestattempts = 7;
            $maxtime = 90;
            $attempttime = 330;
            $factor = 2.0;
            break;
        default:
            throw new invalid_parameter_exception('invalid code length');
    }

    $maxscore = 100.0 * $factor;
    if ($guesses <= $bestattempts) {
        $attemptscore = $maxscore;
    } else {
        $attemptscore = $maxscore - (($guesses - $bestattempts) * 10.0 * $factor);
    }

    $maxtimewindow = $maxtime + 2 * $attempttime;
    if ($timems < ($maxtime * 1000 + 1000)) {
        $timedelta = 0.5000001 * $timems / ($maxtime * 1000 + 1000);
    } else if ($timems <= ($maxtimewindow * 1000 + 1000)) {
        $slope = 10 * $factor / ($attempttime * 1000);
        $timedelta = $slope * ($timems - ($maxtime * 1000 + 1000)) + 0.5000001;
    } else {
        $slope = 10 * $factor / (2 * $attempttime * 1000);
        $timedelta = $slope * ($timems - ($maxtimewindow * 1000 + 1000)) + 0.5000001 + 2 * 10 * $factor;
    }

    $score = $attemptscore - $timedelta;
    $minscore = 1.0;
    if ($score <= $minscore + 10 * $factor) {
        $delta = $minscore + 10 * $factor - $score;
        $deltafactor = 1 / ($delta / 10 + 1);
        $score = $minscore + 10 * $factor * $deltafactor;
        if ($score < $minscore) {
            $score = $minscore;
        }
    }
    if ($helped) {
        $score = $minscore;
    }
    return round($score, 5);
}

/**
 * Format a trusted millisecond duration for storage and display.
 *
 * @param int $timems Duration in milliseconds.
 * @return string
 */
function supermastermind_format_duration($timems) {
    $totalseconds = max(0, (int)floor(((int)$timems) / 1000));
    $hours = intdiv($totalseconds, HOURSECS);
    $minutes = intdiv($totalseconds % HOURSECS, MINSECS);
    $seconds = $totalseconds % MINSECS;
    if ($hours > 0) {
        return sprintf('%d:%02d:%02d', $hours, $minutes, $seconds);
    }
    return sprintf('%d:%02d', $minutes, $seconds);
}

/**
 * Record a module view in the standard Moodle log.
 *
 * @param stdClass $supermastermind Activity record.
 * @param stdClass $course Course record.
 * @param cm_info|stdClass $cm Course module.
 * @param context_module $context Module context.
 */
function supermastermind_view($supermastermind, $course, $cm, $context) {
    $event = \mod_supermastermind\event\course_module_viewed::create([
        'objectid' => $supermastermind->id,
        'context' => $context,
    ]);
    $event->add_record_snapshot('course', $course);
    $event->add_record_snapshot('course_modules', $cm);
    $event->add_record_snapshot('supermastermind', $supermastermind);
    $event->trigger();
}

function supermastermind_user_won_length($supermastermindid, $userid, $length) {
    global $DB;
    return $DB->record_exists('supermastermind_attempts', [
        'supermastermindid' => $supermastermindid,
        'userid' => $userid,
        'codelength' => $length,
        'won' => 1,
    ]);
}

function supermastermind_unlocked_lengths($supermastermind, $userid) {
    $enabled = supermastermind_effective_lengths($supermastermind);
    if (empty($supermastermind->progressionmode) || $supermastermind->progressionmode !== 'sequential') {
        return $enabled;
    }

    $unlocked = [];
    $previous = null;
    foreach ($enabled as $length) {
        if ($previous === null) {
            $unlocked[] = $length;
            $previous = $length;
            continue;
        }
        if (!supermastermind_user_won_length($supermastermind->id, $userid, $previous)) {
            break;
        }
        $unlocked[] = $length;
        $previous = $length;
    }
    return $unlocked;
}

function supermastermind_user_can_view_report($supermastermind, $userid) {
    if (empty($supermastermind->id) || empty($supermastermind->course)) {
        return false;
    }
    try {
        $cm = get_coursemodule_from_instance('supermastermind', $supermastermind->id, $supermastermind->course);
        if (!$cm) {
            return false;
        }
        $context = context_module::instance($cm->id);
        return has_capability('mod/supermastermind:viewreport', $context, $userid);
    } catch (Exception $e) {
        return false;
    }
}

function supermastermind_length_is_unlocked($supermastermind, $userid, $length) {
    return in_array((int)$length, supermastermind_unlocked_lengths($supermastermind, $userid), true);
}

function supermastermind_best_attempts_for_user($supermastermindid, $userid) {
    global $DB;
    $rows = $DB->get_records_sql(
        "SELECT ranked.id, ranked.codelength, ranked.won, ranked.guesses, ranked.points,
                ranked.timems, ranked.timetext, ranked.timecompleted
           FROM (
                 SELECT sa.id, sa.codelength, sa.won, sa.guesses, sa.points,
                        sa.timems, sa.timetext, sa.timecompleted,
                        ROW_NUMBER() OVER (
                            PARTITION BY sa.codelength
                            ORDER BY sa.won DESC, sa.points DESC, sa.guesses ASC,
                                     sa.timems ASC, sa.timecompleted DESC, sa.id DESC
                        ) AS smmrank
                   FROM {supermastermind_attempts} sa
                  WHERE sa.supermastermindid = :smmid AND sa.userid = :userid
                ) ranked
          WHERE ranked.smmrank = 1",
        ['smmid' => $supermastermindid, 'userid' => $userid]
    );
    $best = [];
    foreach ($rows as $row) {
        $length = (int)$row->codelength;
        if (!isset($best[$length])) {
            $best[$length] = $row;
        }
    }
    return $best;
}

function supermastermind_public_state_for_user($supermastermind, $userid) {
    $best = [];
    foreach (supermastermind_best_attempts_for_user($supermastermind->id, $userid) as $length => $row) {
        $best[] = [
            'codelength' => (int)$length,
            'won' => (int)$row->won,
            'guesses' => (int)$row->guesses,
            'points' => (float)$row->points,
            'timems' => (int)$row->timems,
            'timetext' => (string)$row->timetext,
            'timecompleted' => (int)$row->timecompleted,
        ];
    }
    return [
        'enabled' => supermastermind_effective_lengths($supermastermind),
        'unlocked' => supermastermind_unlocked_lengths($supermastermind, $userid),
        'best' => $best,
    ];
}

function supermastermind_add_instance(stdClass $data, $mform = null) {
    global $DB;
    $data = supermastermind_prepare_settings($data);
    $data->timecreated = time();
    $data->timemodified = $data->timecreated;
    $id = $DB->insert_record('supermastermind', $data);
    $data->id = $id;
    supermastermind_grade_item_update($data);
    return $id;
}

function supermastermind_update_instance(stdClass $data, $mform = null) {
    global $DB;
    $data = supermastermind_prepare_settings($data);
    $data->id = $data->instance;
    $data->timemodified = time();
    $DB->update_record('supermastermind', $data);
    supermastermind_grade_item_update($data);
    supermastermind_update_grades($data);
    return true;
}

function supermastermind_delete_instance($id) {
    global $DB;
    $supermastermind = $DB->get_record('supermastermind', ['id' => $id]);
    if (!$supermastermind) {
        return false;
    }
    $DB->delete_records('supermastermind_tokens', ['supermastermindid' => $id]);
    $DB->delete_records('supermastermind_attempts', ['supermastermindid' => $id]);
    $DB->delete_records('supermastermind', ['id' => $id]);
    supermastermind_grade_item_delete($supermastermind);
    return true;
}

/**
 * Add this activity's options to Moodle's course reset form.
 *
 * @param moodleform $mform Reset form.
 */
function supermastermind_reset_course_form_definition(&$mform) {
    $mform->addElement('header', 'supermastermindheader',
        get_string('modulenameplural', 'mod_supermastermind'));
    $mform->addElement('advcheckbox', 'reset_supermastermind_attempts',
        get_string('resetattempts', 'mod_supermastermind'));
}

/**
 * Return this activity's course reset defaults.
 *
 * @param stdClass $course Course record.
 * @return array
 */
function supermastermind_reset_course_form_defaults($course) {
    return ['reset_supermastermind_attempts' => 0];
}

/**
 * Reset Super Master Mind user data for a course.
 *
 * @param stdClass $data Course reset data.
 * @return array Reset status entries.
 */
function supermastermind_reset_userdata($data) {
    global $DB;

    if (empty($data->reset_supermastermind_attempts)) {
        return [];
    }

    $instances = $DB->get_records('supermastermind', ['course' => $data->courseid]);
    $transaction = $DB->start_delegated_transaction();
    foreach ($instances as $instance) {
        // Tokens reference attempts, so transient state must be removed first.
        $DB->delete_records('supermastermind_tokens', ['supermastermindid' => $instance->id]);
        $DB->delete_records('supermastermind_attempts', ['supermastermindid' => $instance->id]);
        supermastermind_grade_item_update($instance, 'reset');
    }
    $transaction->allow_commit();

    return [[
        'component' => get_string('modulenameplural', 'mod_supermastermind'),
        'item' => get_string('resetattempts', 'mod_supermastermind'),
        'error' => false,
    ]];
}

function supermastermind_is_graded($supermastermind) {
    return isset($supermastermind->grademode)
        && in_array($supermastermind->grademode, ['selectedlengths', 'bestpoints'], true);
}

function supermastermind_grade_lengths($supermastermind) {
    if (!supermastermind_is_graded($supermastermind)) {
        return [];
    }
    if (!isset($supermastermind->grademode) || $supermastermind->grademode === 'selectedlengths'
            || $supermastermind->grademode === 'bestpoints') {
        return supermastermind_effective_lengths($supermastermind);
    }
    return [];
}

require_once($CFG->libdir . '/gradelib.php');

function supermastermind_calculate_grade($supermastermind, $userid) {
    global $DB;
    if (!supermastermind_is_graded($supermastermind)) {
        return 0.0;
    }

    $lengths = supermastermind_grade_lengths($supermastermind);
    if (!$lengths) {
        return 0.0;
    }

    list($lengthsql, $lengthparams) = $DB->get_in_or_equal($lengths, SQL_PARAMS_NAMED, 'smmgrade');
    $params = array_merge($lengthparams, [
        'supermastermindid' => $supermastermind->id,
        'userid' => $userid,
    ]);
    $completed = (int)$DB->count_records_sql(
        "SELECT COUNT(DISTINCT codelength)
           FROM {supermastermind_attempts}
          WHERE supermastermindid = :supermastermindid
            AND userid = :userid
            AND won = 1
            AND codelength {$lengthsql}",
        $params
    );

    $max = isset($supermastermind->grademax) ? (float)$supermastermind->grademax : 100.0;
    $completion = min(count($lengths), $completed) / count($lengths);
    return round($max * $completion, 5);
}

function supermastermind_grade_item_update($supermastermind, $grades = null) {
    if (!supermastermind_is_graded($supermastermind)) {
        return supermastermind_grade_item_delete($supermastermind);
    }
    $params = [
        'itemname' => $supermastermind->name,
        'gradetype' => GRADE_TYPE_VALUE,
        'grademax' => isset($supermastermind->grademax) ? $supermastermind->grademax : 100,
        'grademin' => 0,
    ];
    if ($grades === 'reset') {
        $params['reset'] = true;
        $grades = null;
    }
    return grade_update('mod/supermastermind', $supermastermind->course, 'mod', 'supermastermind',
        $supermastermind->id, 0, $grades, $params);
}

function supermastermind_grade_item_delete($supermastermind) {
    global $DB;
    if (!isset($supermastermind->course) || !isset($supermastermind->id)) {
        return GRADE_UPDATE_OK;
    }
    if (!$DB->record_exists('grade_items', [
        'itemtype' => 'mod',
        'itemmodule' => 'supermastermind',
        'iteminstance' => $supermastermind->id,
        'itemnumber' => 0,
    ])) {
        return GRADE_UPDATE_OK;
    }
    return grade_update('mod/supermastermind', $supermastermind->course, 'mod', 'supermastermind',
        $supermastermind->id, 0, null, ['deleted' => 1]);
}

function supermastermind_update_grades($supermastermind, $userid = 0, $nullifnone = true) {
    global $DB;
    if (!isset($supermastermind->course)) {
        $supermastermind = $DB->get_record('supermastermind', ['id' => $supermastermind->id], '*', MUST_EXIST);
    }
    $gradelock = \mod_supermastermind\local\token_lock::acquire_grade((int)$supermastermind->id);
    try {
        if (!supermastermind_is_graded($supermastermind)) {
            supermastermind_grade_item_delete($supermastermind);
            return;
        }
        if ($userid) {
            $userids = [$userid];
            // A targeted recalculation must be able to clear a stale grade after deletion.
            $existinggradeusers = [(int)$userid => true];
        } else {
        $cm = get_coursemodule_from_instance('supermastermind', $supermastermind->id, $supermastermind->course);
        $context = context_module::instance($cm->id);
        $users = get_enrolled_users($context, 'mod/supermastermind:submit', 0, 'u.id', null, 0, 0, true);
        $userids = array_fill_keys(array_map('intval', array_keys($users)), true);
        $attemptusers = $DB->get_fieldset_select('supermastermind_attempts', 'DISTINCT userid',
            'supermastermindid = :supermastermindid', ['supermastermindid' => $supermastermind->id]);
        foreach ($attemptusers as $attemptuserid) {
            $userids[(int)$attemptuserid] = true;
        }
        $existinggradeusers = [];
        $gradeitemid = $DB->get_field('grade_items', 'id', [
            'itemtype' => 'mod',
            'itemmodule' => 'supermastermind',
            'iteminstance' => $supermastermind->id,
            'itemnumber' => 0,
        ]);
        if ($gradeitemid) {
            foreach ($DB->get_fieldset_select('grade_grades', 'userid', 'itemid = :itemid',
                    ['itemid' => $gradeitemid]) as $gradeuserid) {
                $gradeuserid = (int)$gradeuserid;
                $existinggradeusers[$gradeuserid] = true;
                $userids[$gradeuserid] = true;
            }
        }
        $userids = array_keys($userids);
        }
        $grades = [];
        foreach ($userids as $uid) {
        $uid = (int)$uid;
        $score = supermastermind_calculate_grade($supermastermind, $uid);
        if ($score == 0 && $nullifnone) {
            $exists = $DB->record_exists('supermastermind_attempts', [
                'supermastermindid' => $supermastermind->id,
                'userid' => $uid,
            ]);
            if (!$exists) {
                if (isset($existinggradeusers[$uid])) {
                    $grades[$uid] = (object)[
                        'userid' => $uid,
                        'rawgrade' => null,
                    ];
                }
                continue;
            }
        }
        $grades[$uid] = (object)[
            'userid' => $uid,
            'rawgrade' => $score,
        ];
        }
        if ($grades) {
            supermastermind_grade_item_update($supermastermind, $grades);
        } else {
            supermastermind_grade_item_update($supermastermind);
        }
    } finally {
        $gradelock->release();
    }
}
