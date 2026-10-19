# PIB_search_fallback_dropped: Without the extension the search is not case-insensitive any more.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from0 = q~return $DB->sql_like($fieldname, $param, false, false);~;
    $to0 = q~return $DB->sql_like($fieldname, $param, true, false);~;
}
s/\Q$from0\E/$to0/;
