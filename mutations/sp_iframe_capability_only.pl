# SP_iframe_capability_only: the iframe type's lookups ask the capability alone.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~\\mod_interactivevideo\\local\\coursestaff::require_entry_as_staff($context, 'mod/interactivevideo:edit');~;
    $to = q~require_capability('mod/interactivevideo:edit', $context);~;
}
s/\Q$from\E/$to/;
