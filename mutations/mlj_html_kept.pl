# MLJ_HTML_KEPT: an html member that is not a string stays in the answer.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~                unset($data->html);~;
    $to = q~                $data->html = $data->html;~;
}
s/\Q$from\E/$to/;
