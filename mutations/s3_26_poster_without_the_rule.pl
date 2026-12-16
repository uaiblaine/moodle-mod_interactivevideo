# S326_poster_without_the_rule.
BEGIN {
    $from = q~interactivevideo_require_poster_access($course, $cm, $context);~;
    $to = q~~;
}
s/\Q$from\E/$to/;
