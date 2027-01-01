# PMR_EMBED_READER_ONE_ARGUMENT: A player calls the embed reader with the html alone.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~iframeFromHtml(json.html, EMBED_HOSTS)~;
    $to = q~iframeFromHtml(json.html)~;
}
s/\Q$from\E/$to/;
