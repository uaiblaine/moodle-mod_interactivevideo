# S303_any_source_takes_part.
BEGIN {
    $from = q~$source instanceof activity_source~;
    $to = q~true~;
}
s/\Q$from\E/$to/;
