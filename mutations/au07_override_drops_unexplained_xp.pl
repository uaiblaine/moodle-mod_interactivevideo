# AU07_OVERRIDE_DROPS_UNEXPLAINED_XP: an override stores the bare sum of the details.
BEGIN {
    $from = q~(float) $record->xp - $replacedxp + $newxp~;
    $to = q~0.0~;
}
s/\Q$from\E/$to/;
