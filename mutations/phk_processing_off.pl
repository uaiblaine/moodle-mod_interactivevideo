# PHK_processing_off: A server request shows nothing while it runs, so it gets clicked again.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from0 = q~            processing: true,
~;
    $to0 = q~            processing: false,
~;
}
s/\Q$from0\E/$to0/;
