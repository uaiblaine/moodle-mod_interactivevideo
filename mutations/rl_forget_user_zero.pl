# RL_FORGET_USER_ZERO: forgetting learner 0 takes the reconciler's cursor and watermarks.
BEGIN {
    $from = q~        if ($userid <= 0) {
            return;
        }
        $DB->delete_records_select(self::TABLE, 'userid = :userid', ['userid' => $userid]);~;
    $to = q~        $DB->delete_records_select(self::TABLE, 'userid = :userid', ['userid' => $userid]);~;
}
s/\Q$from\E/$to/;
