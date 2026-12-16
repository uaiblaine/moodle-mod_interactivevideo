# fm02_writer_from_a_value: Name the module of a form extension from a value instead of a literal.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~'<div id="iv-m-version" data-value="' . $CFG->branch . '"></div>'~;
    $to = q~'<div id="iv-m-version" class="requirejs" data-plugin="' . $CFG->branch . '"></div>'~;
}
s/\Q$from\E/$to/;
