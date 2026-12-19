# S513_context_not_validated.
BEGIN {
    $from = q~        if ($entered !== null) {
            $entered($activity->context);
        }
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
