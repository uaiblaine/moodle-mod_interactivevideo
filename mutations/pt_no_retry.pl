# PT_NO_RETRY: a probe timeout refuses the file at once again.
BEGIN {
    $from = q~            if ($e->errorcode !== 'ffprobetimeout') {~;
    $to = q~            if (true) {~;
}
s/\Q$from\E/$to/;
