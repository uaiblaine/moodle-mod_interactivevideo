# PGC_ws_no_context: The page service never checks the caller may enter the course and see the activity.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from0 = q~        self::validate_context($context);
~;
    $to0 = q~~;
}
s/\Q$from0\E/$to0/;
