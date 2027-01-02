# DU12_plugin_properties_told: a plugin's refusal leaves with the properties its class adds.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        return new moodle_exception($e->errorcode, $e->module, $e->link, $e->a);
~;
    $to = q~        return $e;
~;
}
s/\Q$from\E/$to/;
