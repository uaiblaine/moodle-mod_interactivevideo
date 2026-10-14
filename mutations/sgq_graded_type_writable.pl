# SGQ_graded_type_writable: A server-graded type is writable from the browser.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        if (static::is_server_graded_type($type)) {
            throw new \moodle_exception('servergradeditem', static::lang_component());
        }
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
