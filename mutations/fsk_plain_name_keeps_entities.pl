# FSK_plain_name_keeps_entities: A plain name keeps the entities format_string() wrote.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~return html_entity_decode(strip_tags($formatted), ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8');~;
    $to = q~return strip_tags($formatted);~;
}
s/\Q$from\E/$to/;
