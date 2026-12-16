# S401_any_class_takes_uploads.
BEGIN {
    $from = q~if (!$source instanceof upload_source) {~;
    $to = q~if (false) {~;
}
s/\Q$from\E/$to/;
