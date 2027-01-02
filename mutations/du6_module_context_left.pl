# DU6_module_context_left: the removed module leaves its context behind.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            context_helper::delete_instance(CONTEXT_MODULE, $made['id']);
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
