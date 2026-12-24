# AU37_SHORT_FIELDS_NOT_DECODED: links in an interaction's short fields keep their token.
BEGIN {
    $from = q~['content', 'text1', 'text2', 'text3', 'iframeurl', 'char1', 'char2', 'char3'],
            'annotationitems'~;
    $to = q~['content', 'text1', 'text2', 'text3'],
            'annotationitems'~;
}
s/\Q$from\E/$to/;
