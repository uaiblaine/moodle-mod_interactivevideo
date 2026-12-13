# bf05_library_ignores_source: List the library while Bunny Stream is out of the video sources.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        if (!self::listed_as_source()) {
            throw new \moodle_exception('bunnylibrary_sourceoff'~;
    $to = q~        if (false) {
            throw new \moodle_exception('bunnylibrary_sourceoff'~;
}
s/\Q$from\E/$to/;
