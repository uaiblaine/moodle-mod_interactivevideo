# GC_limit_inclusive: a population at the limit is refused.
BEGIN {
    $from = q~return $max > 0 && $count > $max;~;
    $to = q~return $max > 0 && $count >= $max;~;
}
s/\Q$from\E/$to/;
