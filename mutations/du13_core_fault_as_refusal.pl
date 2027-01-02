# DU13_core_fault_as_refusal: a fault core reports under a class of its own is read as a refusal.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~ && !preg_match('/^core(_|$)/', $component)) {
~;
    $to = q~) {
~;
}
s/\Q$from\E/$to/;
