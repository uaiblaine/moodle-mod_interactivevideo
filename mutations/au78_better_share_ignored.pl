# AU78_BETTER_SHARE_IGNORED: A better score does not count while more XP is kept from before.
BEGIN {
    $from = q~max($keptshare, self::share_of_worth($completion) ?? 0.0)~;
    $to = q~$keptshare~;
}
s/\Q$from\E/$to/;
