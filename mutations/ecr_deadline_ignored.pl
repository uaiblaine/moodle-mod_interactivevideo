# ECR_DEADLINE_IGNORED: every caption stream is read however long the extraction has run.
BEGIN {
    $from = q~                if ($left <= 0) {~;
    $to = q~                if (false) {~;
}
s/\Q$from\E/$to/;
