# TP04_name_kept: A name attribute stays, so the answer can clobber a page global.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~    const PAGE_HOOK_ATTRIBUTES = ['class', 'style', 'id', 'name', 'action', 'formaction'];~;
    $to = q~    const PAGE_HOOK_ATTRIBUTES = ['class', 'style', 'id', 'action', 'formaction'];~;
}
s/\Q$from\E/$to/;
