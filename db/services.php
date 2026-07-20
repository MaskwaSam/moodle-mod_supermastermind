<?php
defined('MOODLE_INTERNAL') || die();

$functions = [
    'mod_supermastermind_start_attempt' => [
        'classname'   => 'mod_supermastermind\external\start_attempt',
        'methodname'  => 'execute',
        'classpath'   => '',
        'description' => 'Start a server-tokened Super Master Mind game for the current user.',
        'type'        => 'write',
        'capabilities' => 'mod/supermastermind:submit',
        'ajax'        => true,
        'loginrequired' => true,
    ],
    'mod_supermastermind_score_guess' => [
        'classname'   => 'mod_supermastermind\external\score_guess',
        'methodname'  => 'execute',
        'classpath'   => '',
        'description' => 'Score one Super Master Mind guess for a server-tokened game.',
        'type'        => 'write',
        'capabilities' => 'mod/supermastermind:submit',
        'ajax'        => true,
        'loginrequired' => true,
    ],
    'mod_supermastermind_reveal_color' => [
        'classname'   => 'mod_supermastermind\external\reveal_color',
        'methodname'  => 'execute',
        'classpath'   => '',
        'description' => 'Reveal one server-secret color for a tokened Super Master Mind game.',
        'type'        => 'write',
        'capabilities' => 'mod/supermastermind:submit',
        'ajax'        => true,
        'loginrequired' => true,
    ],
    'mod_supermastermind_record_attempt' => [
        'classname'   => 'mod_supermastermind\external\record_attempt',
        'methodname'  => 'execute',
        'classpath'   => '',
        'description' => 'Record a completed Super Master Mind game for the current user.',
        'type'        => 'write',
        'capabilities' => 'mod/supermastermind:submit',
        'ajax'        => true,
        'loginrequired' => true,
    ],
];
