# SK15_package_unbounded: An import package of any size is unpacked.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            $this->require_package_within_limits($file, $packer);
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
