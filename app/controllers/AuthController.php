
<?php
require_once '../app/models/Usuario.php';
require_once '../app/lib/TotpHelper.php';
require_once '../app/lib/CryptoHelper.php';

class AuthController {
    
    public function index() {
        // Crear admin si es la primera vez
        $usuarioModel = new Usuario();
        $usuarioModel->crearAdmin();

        if (isset($_SESSION['user_id'])) {
            header('Location: /home/index');
            exit;
        }

        require_once '../app/views/auth/login.php';
    }

    public function login() {
        if ($_SERVER['REQUEST_METHOD'] == 'POST') {
            $email = trim($_POST['email'] ?? '');
            $password = $_POST['password'] ?? '';

            $usuarioModel = new Usuario();
            $usuario = $usuarioModel->login($email, $password);

            if ($usuario === 'inactivo') {
                $error = "Cuenta inhabilitada. Contacte al administrador.";
                require_once '../app/views/auth/login.php';
                return;

            } elseif ($usuario) {
                // Evaluamos si el usuario ya tiene el 2FA configurado en la base de datos
                $tiene_2fa_activo = isset($usuario['two_factor_enabled']) && 
                                    (int)$usuario['two_factor_enabled'] === 1 && 
                                    !empty($usuario['two_factor_secret']);

                if ($tiene_2fa_activo) {
                    // CASO A: Ya tiene 2FA. Va al "Limbo de Verificación"
                    $_SESSION['pending_2fa_user_id'] = $usuario['id'];
                    $_SESSION['pending_2fa_user_name'] = $usuario['nombre'];
                    $_SESSION['pending_2fa_user_rol'] = $usuario['rol'];

                    // Inicializamos contadores contra fuerza bruta
                    $_SESSION['2fa_attempts'] = 0;
                    unset($_SESSION['2fa_lockout_time']);

                    header('Location: /auth/verificar2faForm');
                    exit;

                } else {
                    // CASO B: No tiene 2FA. Va al "Limbo de Configuración" (Enforced 2FA)
                    $_SESSION['pending_setup_2fa_user_id'] = $usuario['id'];
                    $_SESSION['pending_setup_2fa_user_name'] = $usuario['nombre'];
                    $_SESSION['pending_setup_2fa_user_rol'] = $usuario['rol'];

                    header('Location: /auth/configurar2fa');
                    exit;
                }

            } else {
                $error = "Correo o contraseña incorrectos.";
                require_once '../app/views/auth/login.php';
                return;
            }
        }

        header('Location: /auth/index');
        exit;
    }

    public function verificar2faForm() {
        if (!isset($_SESSION['pending_2fa_user_id'])) {
            header('Location: /auth/index');
            exit;
        }

        require_once '../app/views/auth/verificar2fa.php';
    }

    public function verificar2fa() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            header('Location: /auth/index');
            exit;
        }

        if (!isset($_SESSION['pending_2fa_user_id'])) {
            header('Location: /auth/index');
            exit;
        }

        // Configuración de Fuerza Bruta
        $max_intentos = 3;
        $tiempo_bloqueo = 15 * 60; // 15 minutos

        // 1. Verificar si está bloqueado por intentos fallidos
        if (isset($_SESSION['2fa_lockout_time']) && $_SESSION['2fa_lockout_time'] > time()) {
            $tiempo_restante = ceil(($_SESSION['2fa_lockout_time'] - time()) / 60);
            $error = "Por seguridad, la verificación está bloqueada. Intente de nuevo en $tiempo_restante minutos.";
            require_once '../app/views/auth/verificar2fa.php';
            return;
        }

        $codigo = trim($_POST['codigo'] ?? '');

        if ($codigo === '') {
            $error = "Debe ingresar el código de verificación.";
            require_once '../app/views/auth/verificar2fa.php';
            return;
        }

        $usuarioModel = new Usuario();
        $usuario = $usuarioModel->obtenerPorId($_SESSION['pending_2fa_user_id']);

        if (!$usuario || empty($usuario['two_factor_secret'])) {
            $error = "No se encontró configuración de doble factor para este usuario.";
            require_once '../app/views/auth/verificar2fa.php';
            return;
        }

        $secretPlano = CryptoHelper::decrypt($usuario['two_factor_secret']);

        if (empty($secretPlano)) {
            $error = "No se pudo leer la configuración de doble factor.";
            require_once '../app/views/auth/verificar2fa.php';
            return;
        }

        // 2. Validar el TOTP
        if (!TotpHelper::verifyCode($secretPlano, $codigo)) {
            // Lógica de incremento de fallos
            $_SESSION['2fa_attempts'] = ($_SESSION['2fa_attempts'] ?? 0) + 1;

            if ($_SESSION['2fa_attempts'] >= $max_intentos) {
                $_SESSION['2fa_lockout_time'] = time() + $tiempo_bloqueo;
                $error = "Demasiados intentos fallidos. Verificación bloqueada por 15 minutos.";
            } else {
                $intentos_restantes = $max_intentos - $_SESSION['2fa_attempts'];
                $error = "Código de verificación inválido. Te quedan $intentos_restantes intento(s).";
            }

            require_once '../app/views/auth/verificar2fa.php';
            return;
        }

        // 3. ÉXITO: Limpiamos bloqueos y destruimos el Limbo
        unset($_SESSION['2fa_attempts']);
        unset($_SESSION['2fa_lockout_time']);

        session_regenerate_id(true); // Prevenir fijación de sesión

        $_SESSION['user_id'] = $_SESSION['pending_2fa_user_id'];
        $_SESSION['user_name'] = $_SESSION['pending_2fa_user_name'];
        $_SESSION['user_rol'] = $_SESSION['pending_2fa_user_rol'];

        unset($_SESSION['pending_2fa_user_id']);
        unset($_SESSION['pending_2fa_user_name']);
        unset($_SESSION['pending_2fa_user_rol']);

        header('Location: /home/index');
        exit;
    }

    public function logout() {
        session_destroy();
        header('Location: /auth/index');
        exit;
    }

    public function configurar2fa() {
        // Permitir el acceso si ya está logueado (configuración opcional) 
        // O si viene forzado desde el login (Limbo de Setup)
        if (!isset($_SESSION['user_id']) && !isset($_SESSION['pending_setup_2fa_user_id'])) {
            header('Location: /auth/index');
            exit;
        }

        $user_id = $_SESSION['user_id'] ?? $_SESSION['pending_setup_2fa_user_id'];
        
        $usuarioModel = new Usuario();
        $usuario = $usuarioModel->obtenerPorId($user_id);

        if (!$usuario) {
            header('Location: /auth/index');
            exit;
        }

        if (!empty($usuario['two_factor_secret'])) {
            $secretPlano = CryptoHelper::decrypt($usuario['two_factor_secret']);

            if (!empty($secretPlano)) {
                $secret = $secretPlano;
                $otpauth = TotpHelper::getOtpAuthUrl('GymSystem', $usuario['email'], $secretPlano);
                require_once '../app/views/auth/configurar2fa.php';
                return;
            }
        }

        // Generar un nuevo secreto solo si no existe uno previo
        $secret = TotpHelper::generateSecret();
        $usuarioModel->guardarSecret2FA($usuario['id'], $secret);

        $otpauth = TotpHelper::getOtpAuthUrl('GymSystem', $usuario['email'], $secret);

        require_once '../app/views/auth/configurar2fa.php';
    }

    public function activar2fa() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            header('Location: /auth/index');
            exit;
        }

        if (!isset($_SESSION['user_id']) && !isset($_SESSION['pending_setup_2fa_user_id'])) {
            header('Location: /auth/index');
            exit;
        }

        $user_id = $_SESSION['user_id'] ?? $_SESSION['pending_setup_2fa_user_id'];
        $codigo = trim($_POST['codigo'] ?? '');

        $usuarioModel = new Usuario();
        $usuario = $usuarioModel->obtenerPorId($user_id);

        if (!$usuario || empty($usuario['two_factor_secret'])) {
            $error = "No existe un secreto configurado para activar el doble factor.";
            require_once '../app/views/auth/configurar2fa.php';
            return;
        }

        $secretPlano = CryptoHelper::decrypt($usuario['two_factor_secret']);

        if (empty($secretPlano)) {
            $error = "No se pudo leer la configuración de doble factor.";
            require_once '../app/views/auth/configurar2fa.php';
            return;
        }

        $otpauth = TotpHelper::getOtpAuthUrl('GymSystem', $usuario['email'], $secretPlano);

        if (!TotpHelper::verifyCode($secretPlano, $codigo)) {
            $error = "El código ingresado no es válido.";
            require_once '../app/views/auth/configurar2fa.php';
            return;
        }

        // Activación exitosa en base de datos
        $usuarioModel->activar2FA($usuario['id']);

        // Si el usuario venía forzado desde el Login (Limbo de Setup),
        // lo convertimos en una sesión real para dejarlo entrar.
        if (isset($_SESSION['pending_setup_2fa_user_id'])) {
            session_regenerate_id(true);
            
            $_SESSION['user_id'] = $_SESSION['pending_setup_2fa_user_id'];
            $_SESSION['user_name'] = $_SESSION['pending_setup_2fa_user_name'];
            $_SESSION['user_rol'] = $_SESSION['pending_setup_2fa_user_rol'];

            unset($_SESSION['pending_setup_2fa_user_id']);
            unset($_SESSION['pending_setup_2fa_user_name']);
            unset($_SESSION['pending_setup_2fa_user_rol']);
        }

        $_SESSION['success_message'] = "Doble factor activado correctamente.";
        header('Location: /home/index');
        exit;
    }
}