# PGW_interaction_sort_limit_ignored: Interaction columns sort in the browser whatever the population.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from0 = q~return $max === 0 || self::count($courseid, $groupid) <= $max;~;
    $to0 = q~return true;~;
}
s/\Q$from0\E/$to0/;
