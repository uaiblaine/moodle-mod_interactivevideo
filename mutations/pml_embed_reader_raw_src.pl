# PML_EMBED_READER_RAW_SRC: The players' embed reader returns the address as the provider wrote it.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~return {src: url.href, width: size('width'), height: size('height')};~;
    $to = q~return {src, width: size('width'), height: size('height')};~;
}
s/\Q$from\E/$to/;
