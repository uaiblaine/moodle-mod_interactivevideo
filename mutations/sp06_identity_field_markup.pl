# SP06_identity_field_markup: a learner's identity field is parsed as markup.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~['display', 'filter'].includes(type) ? escapeHtml(data) : data~;
    $to = q~data~;
}
s/\Q$from\E/$to/;
