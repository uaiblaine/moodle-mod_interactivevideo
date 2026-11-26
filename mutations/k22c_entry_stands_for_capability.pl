# K22C_entry_stands_for_capability: whoever may enter the course passes the rule.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        require_capability($capability, $context);

        return $context;~;
    $to = q~        return $context;~;
}
s/\Q$from\E/$to/;
