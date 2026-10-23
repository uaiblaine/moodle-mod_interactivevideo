# MKA_vdocipher_undeclared: The provider stops declaring VdoCipher as an external location.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        $collection->add_external_location_link('vdocipher', [
            'fullname' => 'privacy:metadata:vdocipher:fullname',
            'email' => 'privacy:metadata:vdocipher:email',
            'username' => 'privacy:metadata:vdocipher:username',
            'userid' => 'privacy:metadata:vdocipher:userid',
            'ipaddress' => 'privacy:metadata:vdocipher:ipaddress',
        ], 'privacy:metadata:vdocipher');
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
