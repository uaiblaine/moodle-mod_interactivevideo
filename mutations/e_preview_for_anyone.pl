# E_preview_for_anyone: Grant preview mode to whoever asks for it.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        if (!$requested) {
            return false;
        }
~;
    $to = q~        if (!$requested) {
            return false;
        }
        return true;
~;
}
s/\Q$from\E/$to/;
