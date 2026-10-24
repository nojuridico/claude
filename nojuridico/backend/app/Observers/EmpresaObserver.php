<?php

namespace App\Observers;

use App\Models\Empresa;
use App\Services\GruposPadraoService;

class EmpresaObserver
{
    public function created(Empresa $empresa): void
    {
        GruposPadraoService::garantirParaEmpresa($empresa);
    }
}
