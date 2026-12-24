<?php

namespace App\Fixtures\Laravel11\RemoveSpatieOnceRector;

use Spatie\Once\Cache, App\Services\MyService;

class CommaImports
{
    public function example(MyService $service)
    {
        return once(fn() => $service->run());
    }
}

?>
-----
<?php

namespace App\Fixtures\Laravel11\RemoveSpatieOnceRector;

use App\Services\MyService;

class CommaImports
{
    public function example(MyService $service)
    {
        return once(fn() => $service->run());
    }
}

?>
