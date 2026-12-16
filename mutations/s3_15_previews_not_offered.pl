# S315_previews_not_offered.
BEGIN {
    $from = q~return videosource\dispatch::has_previews() || (~;
    $to = q~return (~;
}
s/\Q$from\E/$to/;
