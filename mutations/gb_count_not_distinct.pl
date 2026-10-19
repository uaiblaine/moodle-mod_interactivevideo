# GB_count_not_distinct: a learner with two gradebook roles counts twice.
BEGIN {
    $from = q~SELECT COUNT(DISTINCT ra.userid)~;
    $to = q~SELECT COUNT(ra.userid)~;
}
s/\Q$from\E/$to/;
