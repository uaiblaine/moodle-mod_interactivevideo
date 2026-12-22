# VS58_poster_of_a_closed_section: the poster rule asks the activity alone, not its section.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~ && $cminfo->get_section_info()->uservisible~;
    $to = q~~;
}
s/\Q$from\E/$to/;
