# V_picker_icon_unencoded: Leave the CSS delimiters of the icon URL as they are.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        $url = str_replace(['"', "'", '(', ')', ' ', '\\\\'], ['%22', '%27', '%28', '%29', '%20', '%5C'], $url);
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
