# ST03_rule_skips_capability: require_staff lets in an enrolled reader without the capability.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        if (!has_any_capability($capabilities, $context)) {
            throw new \\required_capability_exception($context, reset($capabilities), 'nopermissions', '');
        }
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
