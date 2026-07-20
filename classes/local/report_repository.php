<?php
namespace mod_supermastermind\local;

defined('MOODLE_INTERNAL') || die();

/**
 * Participant and history-user queries shared by the report and its tests.
 */
final class report_repository {
    /**
     * Return the number of visible participants.
     */
    public static function count_participants(
        \context_module $context,
        int $supermastermindid,
        bool $activeonly
    ): int {
        global $DB;
        [$from, $where, $params] = self::participant_query($context, $supermastermindid, $activeonly);
        return (int)$DB->count_records_sql("SELECT COUNT(1) {$from} WHERE {$where}", $params);
    }

    /**
     * Return one independently paginated participant page.
     *
     * @return array<int, \stdClass>
     */
    public static function get_participants(
        \context_module $context,
        int $supermastermindid,
        bool $activeonly,
        int $offset,
        int $limit,
        string $fields = 'u.id, u.firstname, u.lastname, u.email'
    ): array {
        global $DB;
        [$from, $where, $params] = self::participant_query($context, $supermastermindid, $activeonly);
        return $DB->get_records_sql(
            "SELECT {$fields} {$from} WHERE {$where} ORDER BY u.lastname, u.firstname, u.id",
            $params,
            $offset,
            $limit
        );
    }

    /**
     * Return a selected participant only when the same visibility rules admit them.
     */
    public static function get_participant(
        \context_module $context,
        int $supermastermindid,
        bool $activeonly,
        int $userid
    ): \stdClass|false {
        global $DB;
        [$from, $where, $params] = self::participant_query($context, $supermastermindid, $activeonly);
        $where .= ' AND u.id = :selectedhistoryuserid';
        $params['selectedhistoryuserid'] = $userid;
        return $DB->get_record_sql(
            "SELECT u.id, u.firstname, u.lastname {$from} WHERE {$where}",
            $params
        );
    }

    /**
     * Return displayable history owners. Deleted accounts are deliberately omitted.
     *
     * @param int[] $userids
     * @return array<int, \stdClass>
     */
    public static function get_history_users(array $userids): array {
        global $DB;
        $userids = array_values(array_unique(array_map('intval', $userids)));
        if (!$userids) {
            return [];
        }
        [$usersql, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'historyuser');
        return $DB->get_records_select(
            'user',
            "id {$usersql} AND deleted = 0",
            $params,
            '',
            'id, firstname, lastname, email'
        );
    }

    /**
     * Build the common participant source used by the grid, selector and selected user.
     *
     * @return array{0: string, 1: string, 2: array}
     */
    private static function participant_query(
        \context_module $context,
        int $supermastermindid,
        bool $activeonly
    ): array {
        [$enrolledsql, $params] = get_enrolled_sql(
            $context,
            'mod/supermastermind:submit',
            0,
            true
        );
        $participantssql = "SELECT enrolled.id AS userid
                              FROM ({$enrolledsql}) enrolled
                             UNION
                            SELECT attemptusers.userid
                              FROM {supermastermind_attempts} attemptusers
                             WHERE attemptusers.supermastermindid = :participantsmmid";
        $params['participantsmmid'] = $supermastermindid;
        $from = "FROM {user} u
                 JOIN ({$participantssql}) participants ON participants.userid = u.id";
        $conditions = ['u.deleted = 0'];
        if ($activeonly) {
            $conditions[] = "EXISTS (
                SELECT 1
                  FROM {supermastermind_attempts} activeattempt
                 WHERE activeattempt.supermastermindid = :activesmmid
                   AND activeattempt.userid = u.id
            )";
            $params['activesmmid'] = $supermastermindid;
        }
        return [$from, implode(' AND ', $conditions), $params];
    }
}
