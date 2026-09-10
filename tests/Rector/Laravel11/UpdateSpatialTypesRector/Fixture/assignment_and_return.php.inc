<?php

namespace App\Fixtures\Laravel11\UpdateSpatialTypesRector;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

Schema::create('locations', function (Blueprint $table) {
    $point = $table->point(column: 'coordinates', srid: 4326);
    return $table->lineString(column: 'path', srid: 3857);
});

?>
-----
<?php

namespace App\Fixtures\Laravel11\UpdateSpatialTypesRector;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

Schema::create('locations', function (Blueprint $table) {
    $point = $table->geometry(column: 'coordinates', subtype: 'point', srid: 4326);
    return $table->geometry(column: 'path', subtype: 'linestring', srid: 3857);
});

?>
