# SNP_section_name_twice_escaped: A section name a course format already formatted shows its entities.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~\mod_interactivevideo\local\sink_text::plain_name($displayoptions->$namefield)~;
    $to = q~$displayoptions->$namefield~;
}
s/\Q$from\E/$to/;
