# SK18_editor_poster_unquoted: The editor's poster goes into url() unquoted.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~                    ? 'url("' + String(posterimage).replace(/["\\\\\\n\\r]/g, encodeURIComponent) + '")'
~;
    $to = q~                    ? 'url(' + posterimage + ')'
~;
}
s/\Q$from\E/$to/;
