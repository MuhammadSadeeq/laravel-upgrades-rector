<?php

namespace App\Http;

class CustomResponse extends \Response
{
    public function throw()
    {
        parent::throw();
    }
}

?>
