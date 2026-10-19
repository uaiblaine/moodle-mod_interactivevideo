# XL_cleanup_ignores_age: the cleanup deletes fresh exports too.
BEGIN {
    $from = q~AND f.timecreated < :cutoff~;
    $to = q~AND f.timecreated < :cutoff + 100000~;
}
s/\Q$from\E/$to/;
