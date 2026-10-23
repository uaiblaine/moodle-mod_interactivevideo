# MKG_vendored_undeclared: The DataTables Bootstrap 4 integration is no longer declared.
# The file has CRLF line ends, so the pattern spans the entry with a non-greedy match.
s{    <library>\r?\n        <location>amd/src/libraries/dataTables\.bootstrap4\.js</location>.*?</library>\r?\n}{}s;
