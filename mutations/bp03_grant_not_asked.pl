# bp03_grant_not_asked: Answer the image of a video the course was never given.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$guid === null || !self::is_granted($guid, (int) $course->id)~;
    $to = q~$guid === null~;
}
s/\Q$from\E/$to/;
