# AU10_ACTIVITY_COUNTS_UNREACHABLE_XP: the whole activity's grades count the whole stored XP.
BEGIN {
    $from = q~report_helper::gradable_xp((float) $record->xp, $details, $completeditems, $items)~;
    $to = q~report_helper::gradable_xp((float) $record->xp, [], [], [])~;
}
s/\Q$from\E/$to/;
