# AU81_CLEAR_FORGETS_THE_SHARE: An own clear forgets what share a teacher's XP was.
BEGIN {
    $from = q~$new['overriddenPercent'] = self::share_of_worth($decoded);~;
    $to = q~$new['overriddenPercent'] = null;~;
}
s/\Q$from\E/$to/;
