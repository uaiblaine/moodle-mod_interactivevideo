# AU05_TEACHERS_CLEAR_KEEPS_THE_XP: a teacher's clear does not start the interaction over.
BEGIN {
    $from = q~$overriddenxp = $keepoverride ? ~;
    $to = q~$overriddenxp = true ? ~;
}
s/\Q$from\E/$to/;
