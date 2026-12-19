# S504_unlisted_code_read.
BEGIN {
    $from = q~        if (!in_array($code, array_column($tracks, 'code'), true)) {~;
    $to = q~        if (false) {~;
}
s/\Q$from\E/$to/;
