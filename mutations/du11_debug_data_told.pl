# DU11_debug_data_told: a refusal leaves with its debug data.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        $e->debuginfo = null;
        return $e;
~;
    $to = q~        return $e;
~;
}
s/\Q$from\E/$to/;
