# SK17_manage_link_any_scheme: The manage table links the stored address whatever its scheme.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~                    const href = externalHref(data);
~;
    $to = q~                    const href = data;
~;
}
s/\Q$from\E/$to/;
