# SGK_graded_type_unchecked: record_graded_completion records an interaction of a client-graded type.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        if (!self::is_server_graded_type($type)) {
            throw new \coding_exception("Interaction {$itemid} is not of a server-graded content type");
        }
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
