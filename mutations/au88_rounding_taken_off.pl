# AU88_ROUNDING_TAKEN_OFF: XP an older quiz rounded loses the rounding.
BEGIN {
    $from = q~round($counted) === $xp~;
    $to = q~false~;
}
s/\Q$from\E/$to/;
