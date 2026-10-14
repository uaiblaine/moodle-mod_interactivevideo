# SGO_subclass_writes_parent_tables: A subclass that did not override record_graded_completion writes this module's tables.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        if (static::class !== self::class) {
            throw new \coding_exception(static::class . ' must override record_graded_completion()');
        }
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
