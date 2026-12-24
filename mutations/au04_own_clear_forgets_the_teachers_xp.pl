# AU04_OWN_CLEAR_FORGETS_THE_TEACHERS_XP: the learner's own clear forgets the XP a teacher gave.
BEGIN {
    $from = q~$overriddenxp = $keepoverride ? ~;
    $to = q~$overriddenxp = false ? ~;
}
s/\Q$from\E/$to/;
