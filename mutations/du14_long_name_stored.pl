# DU14_long_name_stored: a name is stored as long as it came.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~core_text::substr(trim((string) ($video->name ?? '')) ?: 'Untitled', 0, 255);~;
    $to = q~trim((string) ($video->name ?? '')) ?: 'Untitled';~;
}
s/\Q$from\E/$to/;
