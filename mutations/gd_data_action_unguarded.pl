# GD_data_action_unguarded: get_report_data_by_group builds the rows of any population.
BEGIN {
    $from = q~        \mod_interactivevideo\local\report_population::require_within_limit((int) $cm->course, $groupid);
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
