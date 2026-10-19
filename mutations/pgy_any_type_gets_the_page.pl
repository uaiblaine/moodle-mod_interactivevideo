# PGY_any_type_gets_the_page: Every content type is handed one page as if it were its population.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from0 = q~if (instance.constructor && instance.constructor.reportScope === 'server') {~;
    $to0 = q~if (true) {~;
}
s/\Q$from0\E/$to0/;
