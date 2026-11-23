# UQC_SHRINK_FROM_PLAN: the next size is computed from the planned size, not the one just sent.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~shrunkChunkSize(range.end - range.start, body.maxchunkbytes)~;
    $to = q~shrunkChunkSize(size, body.maxchunkbytes)~;
}
s/\Q$from\E/$to/;
