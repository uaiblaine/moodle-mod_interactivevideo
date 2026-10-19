# RTK_chunk_not_readonly: the chunk service holds the session lock.
s/('mod_interactivevideo_get_report_export_chunk' => \[.*?)'readonlysession' => true,/$1/s;
