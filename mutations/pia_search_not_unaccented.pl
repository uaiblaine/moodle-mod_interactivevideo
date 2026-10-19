# PIA_search_not_unaccented: The unaccent branch returns core's LIKE, so PostgreSQL stays accent-sensitive.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from0 = q~return "unaccent($fieldname) ILIKE unaccent($param) ESCAPE '\\\\'";~;
    $to0 = q~return $DB->sql_like($fieldname, $param, false, false);~;
}
s/\Q$from0\E/$to0/;
