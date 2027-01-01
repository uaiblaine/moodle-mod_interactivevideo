# PF_COURSE_END_SCREEN_REFUSED: the course default end screen is not found for its own learners.
BEGIN {
    $from = q~        if (!in_array($filearea, ['posterimage', 'endscreentext'], true)) {~;
    $to = q~        if (!in_array($filearea, ['posterimage'], true)) {~;
}
s/\Q$from\E/$to/;
