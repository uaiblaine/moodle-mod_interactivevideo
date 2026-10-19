# PHI_interaction_sorts_on_server: An interaction column offers a sort the server does not apply.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from0 = q~orderable: !serverMode && Boolean(access.interactionsort),~;
    $to0 = q~orderable: Boolean(access.interactionsort),~;
}
s/\Q$from0\E/$to0/;
