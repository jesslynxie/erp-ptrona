        // ====================================================================
        // EMPLOYEES / ACCESS CONTROL (khusus Master Admin)
        // ====================================================================
        case 'get_employees':
            emp_list($pdo, $reqData);
            break;
        case 'create_employee':
            emp_save($pdo, $reqData, true);
            break;
        case 'update_employee':
            emp_save($pdo, $reqData, false);
            break;
        case 'reset_employee_password':
            emp_reset_password($pdo, $reqData);
            break;
        case 'delete_employee':
            emp_delete($pdo, $reqData);
            break;

