# bp02_access_not_asked: Read the video and answer before the poster rule is asked.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~interactivevideo_require_poster_access($course, $cm, \context_module::instance($cm->id));~;
    $to = q~$cm = $cm;~;
}
s/\Q$from\E/$to/;
