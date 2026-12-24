# AU58_FAILED_RETAKE_KEEPS_THE_XP: a grader's withdrawal of a scored interaction keeps the XP a teacher gave.
BEGIN {
    $from = q~&& ($ownunmark || in_array($completioninputs['tracking'][$toggledid], ['manual', 'view'], true))~;
    $to = q~&& true~;
}
s/\Q$from\E/$to/;
