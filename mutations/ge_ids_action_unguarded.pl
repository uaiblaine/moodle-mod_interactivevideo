# GE_ids_action_unguarded: get_logs_by_userids takes any number of ids.
BEGIN {
    $from = q~        \mod_interactivevideo\local\report_population::require_ids_within_limit(count($userids));
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
