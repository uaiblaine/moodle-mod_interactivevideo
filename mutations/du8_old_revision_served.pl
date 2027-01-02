# DU8_old_revision_served: the course revision stays below the copies cached before the rollback.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~                $revision = (int) $DB->get_field('course', 'cacherev', ['id' => $courseid]);
~;
    $to = q~                $revision = 0;
~;
}
s/\Q$from\E/$to/;
