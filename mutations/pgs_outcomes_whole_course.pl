# PGS_outcomes_whole_course: The outcome summary counts every rated user, not the filtered population.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from0 = q~                AND gg.userid IN (SELECT u.id FROM $from WHERE $where)
           GROUP BY~;
    $to0 = q~           GROUP BY~;
}
BEGIN {
    $from1 = q~           GROUP BY gg.itemid, gg.finalgrade",
            $params + $itemparams~;
    $to1 = q~           GROUP BY gg.itemid, gg.finalgrade",
            $itemparams~;
}
s/\Q$from0\E/$to0/;
s/\Q$from1\E/$to1/;
