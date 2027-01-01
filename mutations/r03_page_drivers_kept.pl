# R03_page_drivers_kept: popover, command, contenteditable and autofocus survive.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        'popover', 'popovertarget', 'popovertargetaction', 'command', 'commandfor', 'contenteditable', 'autofocus',~;
    $to = q~~;
}
s/\Q$from\E/$to/;
