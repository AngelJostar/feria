<?php

namespace App\Http\Controllers;

use App\Services\CustomerMxDollarWallets;
use App\Services\MxDollarAdministration;
use App\Services\MxDollarChain;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;

class MxDollarAdministrationController extends Controller
{
    public function index(): View
    {
        return view('admin.mx-dollar', ['mxDollarConfig' => [
            'network' => config('mx-dollar.network'), 'networkLabel' => config('mx-dollar.network_name'),
            'chainId' => config('mx-dollar.chain_id'), 'rpcUrl' => config('mx-dollar.rpc_url'),
            'explorerUrl' => config('mx-dollar.explorer_url'), 'testnet' => config('mx-dollar.testnet'),
            'contractAddress' => CustomerMxDollarWallets::contractAddress(),
            'adminAddress' => MxDollarChain::TREASURY, 'decimals' => 6,
            'deploymentUrl' => config('mx-dollar.deployment_url'),
            'economics' => config('mx-dollar.economics'),
            'routes' => ['show' => route('mx-dollar.show'), 'sync' => route('mx-dollar.sync'), 'reserve' => route('mx-dollar.reserve'),
                'redemption' => route('mx-dollar.redemption'), 'cancelRedemption' => route('mx-dollar.redemption.cancel', ['id' => '__ID__']), 'artifact' => route('mx-dollar.artifact')],
        ]]);
    }

    public function show(MxDollarAdministration $administration): JsonResponse
    {
        return $this->json($administration->overview());
    }

    public function sync(MxDollarAdministration $administration): JsonResponse
    {
        $result = $administration->synchronize();

        return $this->json($administration->overview($result['chain']) + ['syncError' => $result['syncError']]);
    }

    public function artifact(MxDollarChain $chain): JsonResponse
    {
        return $this->json($chain->artifact());
    }

    public function reserve(MxDollarAdministration $administration): never
    {
        $administration->rejectSimulationWrite();
    }

    public function redemption(MxDollarAdministration $administration): never
    {
        $administration->rejectSimulationWrite();
    }

    public function cancelRedemption(string $id, MxDollarAdministration $administration): never
    {
        $administration->rejectSimulationWrite();
    }

    private function json(array $data): JsonResponse
    {
        return response()->json($data)->header('Cache-Control', 'no-store, private');
    }
}
