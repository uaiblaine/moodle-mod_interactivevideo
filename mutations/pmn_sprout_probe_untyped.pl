# PMN_SPROUT_PROBE_UNTYPED: SproutVideo's probe lets jQuery choose the data type again.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$.ajax({url: iframeurl, dataType: 'text'}).catch(~;
    $to = q~$.get(iframeurl).catch(~;
}
s/\Q$from\E/$to/;
