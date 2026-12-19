# S502_file_activity_asked.
BEGIN {
    $from = q~        if ($activity->source !== 'url') {~;
    $to = q~        if (false) {~;
}
s/\Q$from\E/$to/;
