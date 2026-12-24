# AU70_EXPORT_WRITES_ENTITIES: an export writes a tag as the entity an author may have written.
BEGIN {
    $from = q~.replace(/</g, '\\\\u003c')~;
    $to = q~.replace(/</g, '&lt;')~;
}
s/\Q$from\E/$to/;
