# SA_report_data_capability_only: get_report_data_by_group asks the capability alone.
# The pattern stops at the next case, so it can only change the action it names.
s/(\n    case 'get_report_data_by_group':(?:(?!\n    case ').)*?)\\mod_interactivevideo\\local\\coursestaff::require_staff\(\$modulecontext, 'mod\/interactivevideo:viewreport'\)/$1require_capability('mod\/interactivevideo:viewreport', \$modulecontext)/s;
