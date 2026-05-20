<?php
require_once '../app/models/Usuario.php';

class UsuariosController {

    // Seguridad: Solo el ADMIN puede gestionar usuarios
    private function verificarAuth() {
      // 1. Login
        if (!isset($_SESSION['user_id'])) {
            header('Location: /auth/index');
            exit;
        }
        // 2. Rol
        if (!isset($_SESSION['user_rol']) || $_SESSION['user_rol'] != 'admin') {
            header('Location: /home/index');
            exit;
        }

        // NUEVO: Generar el token si el usuario ya estaba logueado desde antes
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
    }

    // Función auxiliar para validar CSRF
    private function verificarCSRF() {
        $token_recibido = $_POST['csrf_token'] ?? '';
        if (empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $token_recibido)) {
            die("Petición rechazada: Falla de validación de seguridad CSRF.");
        }
    }

    public function index() {
        $this->verificarAuth();
        $usuarioModel = new Usuario();
        $usuarios = $usuarioModel->obtenerTodos();
        require_once '../app/views/usuarios/index.php';
    }

    public function crear() {
        $this->verificarAuth();
        require_once '../app/views/usuarios/crear.php';
    }

    public function guardar() {
        $this->verificarAuth();
        if ($_SERVER['REQUEST_METHOD'] == 'POST') {
            
            // NUEVO 1: Validar origen de la petición (Anti-CSRF)
            $this->verificarCSRF();

            // NUEVO 2: Saneamiento de entradas (Sanitization)
            $email = filter_var(trim($_POST['email'] ?? ''), FILTER_SANITIZE_EMAIL);
            
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                die("Error: Formato de correo inválido.");
            }

            $datos = [
                'nombre' => trim($_POST['nombre'] ?? ''),
                'email' => $email,
                'password' => $_POST['password'] ?? '',
                'rol' => trim($_POST['rol'] ?? '')
            ];

            $usuarioModel = new Usuario();
            if ($usuarioModel->crear($datos)) {
                header('Location: /usuarios/index');
            } else {
                echo "Error al crear usuario.";
            }
        }
    }

    public function editar($id) {
        $this->verificarAuth();
        $usuarioModel = new Usuario();
        $usuario = $usuarioModel->obtenerPorId($id);
        require_once '../app/views/usuarios/editar.php';
    }

    public function actualizar() {
        $this->verificarAuth();
        if ($_SERVER['REQUEST_METHOD'] == 'POST') {
            
            // NUEVO 1: Validar origen de la petición (Anti-CSRF)
            $this->verificarCSRF();

            // NUEVO 2: Saneamiento de entradas
            $email = filter_var(trim($_POST['email'] ?? ''), FILTER_SANITIZE_EMAIL);

            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                die("Error: Formato de correo inválido.");
            }

            $datos = [
                'id' => (int)($_POST['id'] ?? 0),
                'nombre' => trim($_POST['nombre'] ?? ''),
                'email' => $email,
                'password' => $_POST['password'] ?? '', 
                'rol' => trim($_POST['rol'] ?? '')
            ];

            $usuarioModel = new Usuario();
            if ($usuarioModel->actualizar($datos)) {
                header('Location: /usuarios/index');
            }
        }
    }

    // --- CAMBIO DE ESTADO ---
    public function cambiarEstado() {
        $this->verificarAuth();
        
        // NUEVO 3: Las acciones que alteran la base de datos JAMÁS deben ser por GET.
        // OWASP penaliza cambiar estados a través de la URL (ej. /usuarios/cambiarEstado/1/inactivo)
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            header('Location: /usuarios/index');
            exit;
        }

        $this->verificarCSRF();

        $id = (int)($_POST['id'] ?? 0);
        $estado = trim($_POST['estado'] ?? '');

        // Protección: No puedes desactivarte a ti mismo
        if ($id === (int)$_SESSION['user_id']) {
            echo "<script>
                    alert('Seguridad: No puedes desactivar tu propia cuenta.'); 
                    window.location.href='/usuarios/index';
                  </script>";
            return;
        }

        if ($id > 0 && in_array($estado, ['activo', 'inactivo'])) {
            $usuarioModel = new Usuario();
            $usuarioModel->cambiarEstado($id, $estado);
        }
        
        header('Location: /usuarios/index');
    }
}