@include('errors.layout', ['code' => $exception->getStatusCode(), 'title' => 'Halaman tidak bisa dibuka', 'message' => 'Kembali, lalu buka lagi dari menu.', 'action' => 'back'])
