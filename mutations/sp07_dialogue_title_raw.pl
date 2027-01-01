# SP07_dialogue_title_raw: the player dialogue prints the page title raw inside its iframe's title attribute.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~title="{{title}}"~;
    $to = q~title="{{{title}}}"~;
}
s/\Q$from\E/$to/;
