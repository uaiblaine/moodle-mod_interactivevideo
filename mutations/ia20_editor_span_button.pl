# IA20_EDITOR_SPAN_BUTTON: A menu of the editor is a span the keyboard skips.
BEGIN {
    $from = q~            <button type="button" id="showcontrols"~;
    $to = q~            <span role="button" id="showcontrols"~;
}
s/\Q$from\E/$to/;
