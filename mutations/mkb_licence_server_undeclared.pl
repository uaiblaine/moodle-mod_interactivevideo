# MKB_licence_server_undeclared: The provider stops declaring the licence server.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        $collection->add_external_location_link('licenseserver', [
            'sitename' => 'privacy:metadata:licenseserver:sitename',
            'email' => 'privacy:metadata:licenseserver:email',
            'component' => 'privacy:metadata:licenseserver:component',
        ], 'privacy:metadata:licenseserver');
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
