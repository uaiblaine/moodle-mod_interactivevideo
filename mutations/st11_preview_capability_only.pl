# ST11_preview_capability_only: Preview is granted on the capability alone.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        return \\mod_interactivevideo\\local\\coursestaff::is_staff($context, $editororreporter)
~;
    $to = q~        return has_any_capability($editororreporter, $context)
~;
}
s/\Q$from\E/$to/;
