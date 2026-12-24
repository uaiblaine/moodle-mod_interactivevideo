# AU40_GROUP_IGNORED: a viewer counts learners of groups that are not theirs.
BEGIN {
    $from = q~if ($groupids === null) {~;
    $to = q~if (true) {~;
}
s/\Q$from\E/$to/;
