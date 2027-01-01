# SP05_rutube_any_sender: any window of the Rutube origin may speak for the player.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~ && event.source === iframe.contentWindow;~;
    $to = q~;~;
}
s/\Q$from\E/$to/;
