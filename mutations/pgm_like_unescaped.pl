# PGM_like_unescaped: The search term's wildcards act as wildcards.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from0 = q~$like = '%' . $DB->sql_like_escape($search) . '%';~;
    $to0 = q~$like = '%' . $search . '%';~;
}
s/\Q$from0\E/$to0/;
