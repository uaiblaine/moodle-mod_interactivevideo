# SGP_unknown_type_writable: A type no enabled content type declares is writable from the browser.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        if (static::get_contenttype_handler($type) === null) {
            throw new \moodle_exception('contenttypeunknown', 'mod_interactivevideo');
        }
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
