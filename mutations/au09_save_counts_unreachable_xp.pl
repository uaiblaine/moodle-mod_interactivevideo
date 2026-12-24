# AU09_SAVE_COUNTS_UNREACHABLE_XP: the grade of a save counts the whole stored XP.
BEGIN {
    $from = q~report_helper::gradable_xp((float) $progress->xp, $details, $completed, $inputs['items'])~;
    $to = q~report_helper::gradable_xp((float) $progress->xp, [], [], [])~;
}
s/\Q$from\E/$to/;
