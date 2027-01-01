# SA_delete_record_capability_only: delete_progress_by_id asks the capability alone.
# The pattern stops at the next case, so it can only change the action it names.
s/(\n    case 'delete_progress_by_id':(?:(?!\n    case ').)*?)\\mod_interactivevideo\\local\\coursestaff::require_staff\(\$modulecontext, 'mod\/interactivevideo:editreport'\)/$1require_capability('mod\/interactivevideo:editreport', \$modulecontext)/s;
