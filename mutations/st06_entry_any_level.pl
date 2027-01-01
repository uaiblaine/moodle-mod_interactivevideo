# ST06_entry_any_level: An authoring entry accepts any context level.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            throw new \\moodle_exception('invalidcontext');
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
