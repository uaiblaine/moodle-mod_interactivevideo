# PGO_threshold_not_the_activitys: The completion filter splits at a fixed 50 % instead of the activity's threshold.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from0 = q~$threshold = (int) $this->instance->completionpercentage;~;
    $to0 = q~$threshold = 50;~;
}
s/\Q$from0\E/$to0/;
