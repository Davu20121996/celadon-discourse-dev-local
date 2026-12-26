<?php

namespace App\MiniCrm\Http;

use App\MiniCrm\Services\Crm;
use App\MiniCrm\Services\GlpiSlots;
use Illuminate\Http\Request;

final class GlpiSlotsController
{
    public function previewApartment(Request $r)
    {
        Crm::allow($r,'bql');
        $d=$r->validate(['reference'=>'required|string|max:64']);
        return response()->json(['data'=>GlpiSlots::apartmentImportPreview(trim($d['reference']))]);
    }

    public function cloneApartment(Request $r)
    {
        Crm::allow($r,'bql');
        $d=$r->validate(['glpi_asset_id'=>'required|integer|min:1','code'=>'required|string|max:64']);
        return response()->json(['data'=>GlpiSlots::cloneApartment($r,(int)$d['glpi_asset_id'],$d['code'])]);
    }

    public function cloneAll(Request $r)
    {
        Crm::allow($r,'bql');
        $d=$r->validate(['offset'=>'required|integer|min:0|max:1000000']);
        return response()->json(['data'=>GlpiSlots::cloneApartmentPage($r,(int)$d['offset'])]);
    }

    public function cloneDev(Request $r)
    {
        Crm::allow($r);
        $d=$r->validate(['bedrooms'=>'required|integer|in:2']);
        return response()->json(['data'=>GlpiSlots::cloneDevApartment($r,(int)$d['bedrooms'])]);
    }
    public function index(Request $r,int $apartment)
    {
        Crm::allow($r,'bql');
        return response()->json(['data'=>GlpiSlots::view($apartment)]);
    }

    public function compare(Request $r,int $apartment)
    {
        Crm::allow($r,'bql');
        return response()->json(['data'=>GlpiSlots::compare($apartment)]);
    }

    public function addDepartmentMembers(Request $r,int $apartment)
    {
        // Staff with apartment-management permissions may explicitly confirm the additions.
        Crm::allow($r,'bql');
        return response()->json(['data'=>GlpiSlots::addDepartmentMembers($r,$apartment)]);
    }

    public function importParking(Request $r,int $apartment)
    {
        Crm::allow($r,'bql');
        return response()->json(['data'=>GlpiSlots::importParking($r,$apartment)]);
    }

    public function applyBedrooms(Request $r,int $apartment)
    {
        Crm::allow($r,'bql');
        return response()->json(['data'=>GlpiSlots::applyBedrooms($r,$apartment)]);
    }
}
