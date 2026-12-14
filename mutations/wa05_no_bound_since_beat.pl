BEGIN {
    $from = q~return max(0.0, min($sincebeat, $sincestart, $allowance));~;
    $to = q~return max(0.0, min($sincestart, $allowance));~;
}
s/\Q$from\E/$to/;
