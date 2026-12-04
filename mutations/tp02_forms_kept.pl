# TP02_forms_kept: Forms, controls and plug-ins stay in a provider answer.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        'form', 'input', 'button', 'select', 'option', 'object', 'embed', 'frame', 'frameset', 'applet', 'portal',
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
