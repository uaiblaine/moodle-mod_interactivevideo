# PL_type_not_asked: the loader builds the id without asking the grammar.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~typeof type === 'string' && TYPE.test(type) ? BUILT_IN + type : null~;
    $to = q~BUILT_IN + type~;
}
s/\Q$from\E/$to/;
