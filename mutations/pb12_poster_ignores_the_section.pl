# PB12_poster_ignores_the_section
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~ && $cminfo->get_section_info()->uservisible~;
    $to = q~~;
}
s/\Q$from\E/$to/;
