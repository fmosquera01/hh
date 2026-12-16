<?php
declare(strict_types=1);

namespace GlpiPlugin\Hh;

use CommonDBTM;
use CommonGLPI;
use Computer;
use Phone;

/** Read-only native asset and warranty/contract view for GLPI 11. */
final class RepairTab extends CommonGLPI
{
    public static function getTypeName($nb = 0): string
    {
        return __('Gestión de reparaciones', 'hh');
    }

    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if ($withtemplate || !Rights::can(Rights::READ) || !$item instanceof CommonDBTM) {
            return '';
        }
        if (!in_array($item::getType(), Reports::getAssetTypes(), true)) {
            return '';
        }
        return self::getTypeName();
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        if (!Rights::can(Rights::READ) || !$item instanceof CommonDBTM
            || !in_array($item::getType(), Reports::getAssetTypes(), true)) {
            return true;
        }

        $isHandheld = $item instanceof Phone
            && RepairWorkflow::normalize(Reports::dropdownName('glpi_phonetypes', (int) (($item->fields ?? [])['phonetypes_id'] ?? 0))) === 'handheld';
        if (!$isHandheld) {
            $fields = $item->fields ?? [];
            $itemType = $item::getType();
            $itemId = (int) $item->getID();
            $native = self::loadGenericAssetInfo($item);
            $warrantyStart = self::validDate($native['buy_date'] ?? null)
                ? (string) $native['buy_date']
                : (string) ($native['warranty_date'] ?? '');
            $warrantyEnd = self::addMonths($warrantyStart, (int) ($native['warranty_duration'] ?? 0));
            $today = date('Y-m-d');
            $currentContracts = array_values(array_filter(
                $native['contracts'],
                static fn(array $contract): bool => self::isContractCurrent($contract, $today)
            ));
            $tracking = self::loadLatestRepairTracking($itemType, $itemId);
            $repairCount = self::countRepairRecords($itemType, $itemId);

            echo "<div class='container-fluid hh-repairs'>";
            echo "<style>
                .hh-repairs{font-size:12px;line-height:1.22;padding:.25rem}
                .hh-repairs .hh-hero{border:0;border-radius:.55rem;background:linear-gradient(120deg,#17365d,#245b83);color:#fff}
                .hh-repairs .hh-hero .card-body{padding:.45rem .55rem!important}
                .hh-repairs .hh-hero h2{font-size:.92rem;line-height:1.1;margin:0 0 .3rem}
                .hh-repairs .hh-asset-detail{height:100%;border:1px solid rgba(255,255,255,.18);border-radius:.3rem;padding:.2rem .32rem;background:rgba(255,255,255,.05)}
                .hh-repairs .hh-detail-label{font-size:.6rem;line-height:1.05;color:#d8e6f2;margin-bottom:.04rem}
                .hh-repairs .hh-asset-detail strong{font-size:.7rem;line-height:1.1;overflow-wrap:anywhere;white-space:normal}
                .hh-repairs .row.g-2{--tblr-gutter-x:.3rem;--tblr-gutter-y:.3rem}
                .hh-repairs .card{margin-bottom:.6rem}
                .hh-repairs .card-header{padding:.5rem .7rem}
                .hh-repairs .card-body{padding:.6rem .7rem}
                .hh-repairs .hh-repair-tabs .hh-tab-radio{position:absolute;opacity:0;pointer-events:none}
                .hh-repairs .hh-repair-tabs .hh-tab-label{display:inline-block;margin:0;padding:.32rem .65rem;border:1px solid var(--tblr-border-color,#dce1e7);background:var(--tblr-bg-surface-secondary,#f8fafc);color:var(--tblr-body-color,#334155);cursor:pointer;font-size:.82rem}
                .hh-repairs .hh-repair-tabs .hh-tab-label:first-of-type{border-radius:.35rem 0 0 .35rem}
                .hh-repairs .hh-repair-tabs .hh-tab-label:last-of-type{border-radius:0 .35rem .35rem 0;margin-left:-1px}
                .hh-repairs .hh-repair-tabs .hh-tab-radio:checked + .hh-tab-label{background:var(--tblr-bg-surface,#fff);color:var(--tblr-primary,#206bc4);border-bottom-color:var(--tblr-bg-surface,#fff);font-weight:600;position:relative;z-index:1}
                .hh-repairs .hh-repair-tabs .hh-tab-panel{display:none;padding-top:.55rem}
                .hh-repairs .hh-repair-tabs input.hh-tab-radio:nth-of-type(1):checked ~ .hh-tab-panels [data-hh-panel='drafts'],
                .hh-repairs .hh-repair-tabs input.hh-tab-radio:nth-of-type(2):checked ~ .hh-tab-panels [data-hh-panel='history']{display:block}
                .hh-repairs iframe{display:block;width:100%;border:0;background:transparent;overflow:hidden}
            </style>";
            echo "<div class='card hh-hero mb-2'><div class='card-body'>";
            echo "<h2>" . self::e(__('Gestión de reparaciones', 'hh')) . "</h2>";
            echo "<div class='row g-2'>";
            self::assetDetail(__('Activo', 'hh'), (string) ($fields['name'] ?? ($itemType . ' #' . $itemId)));
            self::assetDetail(__('Número de activo fijo', 'hh'), (string) ($fields['otherserial'] ?? ''));
            self::assetDetail(__('Número de serie', 'hh'), (string) ($fields['serial'] ?? ''));
            self::assetDetail(__('Fabricante', 'hh'), (string) ($native['manufacturer'] ?? ''));
            self::assetDetail(__('Modelo', 'hh'), (string) ($native['model'] ?? ''));
            self::assetDetail(__('Fecha de compra', 'hh'), self::displayDate($native['buy_date'] ?? null));
            self::assetDetail(__('Valor de compra', 'hh'), self::displayMoney($native['purchase_value'] ?? null));
            self::assetDetail(__('Fin de garantía del equipo', 'hh'), self::displayDate($warrantyEnd));
            self::assetDetail(__('Estado', 'hh'), (string) ($native['status'] ?? ''));
            self::assetDetail(__('Proveedor del contrato', 'hh'), $currentContracts !== [] ? (string) ($currentContracts[0]['contract_supplier'] ?? '') : '—');
            self::assetDetail(__('Tipo de contrato', 'hh'), $currentContracts !== [] ? (string) ($currentContracts[0]['contract_type'] ?? '—') : '—');
            self::assetDetail(__('Inicio de contrato', 'hh'), $currentContracts !== [] ? self::displayDate($currentContracts[0]['begin_date'] ?? null) : '—');
            self::assetDetail(__('Fin de contrato', 'hh'), $currentContracts !== [] ? self::displayDate($currentContracts[0]['contract_end_date'] ?? null) : '—');
            self::assetDetail(__('Fecha de última reparación', 'hh'), self::displayDate($tracking['returned_at'] ?? null));
            self::assetDetail(__('Fecha de envío al proveedor', 'hh'), self::displayDate($tracking['sent_at'] ?? null));
            self::assetDetail(__('Última guía de salida', 'hh'), (string) ($tracking['guide_number'] ?? '—') ?: '—');
            self::assetDetail(__('Total de reparaciones', 'hh'), (string) $repairCount);
            echo "</div></div></div>";
            // El seguimiento operativo permanece en el historial nativo de GLPI;
            // esta vista general se concentra en las cotizaciones del activo.
            $baseUrl = '/plugins/hh/front/quotes.php?embedded=1&itemtype=' . rawurlencode($itemType) . '&items_id=' . $itemId;
            $draftsUrl = $baseUrl . '&view=drafts';
            $historyUrl = '/plugins/hh/front/history.php?embedded=1&itemtype=' . rawurlencode($itemType) . '&items_id=' . $itemId;
            $tabPrefix = 'hh-repair-' . strtolower($itemType) . '-' . $itemId;
            $draftsTabId = $tabPrefix . '-drafts';
            $historyTabId = $tabPrefix . '-history';
            echo "<div class='card mb-2'><div class='card-body p-2'><div class='hh-repair-tabs'>";
            echo "<input class='hh-tab-radio' type='radio' name='" . self::e($tabPrefix) . "' id='" . self::e($draftsTabId) . "' checked>";
            echo "<label class='hh-tab-label' for='" . self::e($draftsTabId) . "'>Cotizaciones en borrador</label>";
            echo "<input class='hh-tab-radio' type='radio' name='" . self::e($tabPrefix) . "' id='" . self::e($historyTabId) . "'>";
            echo "<label class='hh-tab-label' for='" . self::e($historyTabId) . "'>Historial</label>";
            echo "<div class='hh-tab-panels'>";
            echo "<div class='hh-tab-panel' data-hh-panel='drafts'><iframe title='Cotizaciones en borrador del activo' src='" . self::e($draftsUrl) . "' scrolling='no' style='height:140px' loading='eager'></iframe></div>";
            echo "<div class='hh-tab-panel' data-hh-panel='history'><iframe title='Historial de reparaciones del activo' src='" . self::e($historyUrl) . "' scrolling='no' style='height:140px' loading='lazy'></iframe></div>";
            echo "</div></div></div></div>";
            echo "<script>
                (function(){
                    const root=document.querySelector('.hh-repairs');
                    if(!root)return;
                    const frames=Array.from(root.querySelectorAll("[data-hh-panel='drafts'] iframe,[data-hh-panel='quotes'] iframe"));
                    const applyHeight=function(frame,value){
                        const height=Number(value);
                        if(Number.isFinite(height)&&height>0){
                            const next=Math.max(140,Math.ceil(height));
                            if(Math.abs(frame.clientHeight-next)>2)frame.style.height=next+'px';
                        }
                    };
                    const measure=function(frame){
                        try{
                            const doc=frame.contentDocument;
                            if(!doc)return;
                            const content=doc.querySelector('.hh-gq,.hh-quotes')||doc.body;
                            if(!content)return;
                            const height=Math.max(content.scrollHeight,content.getBoundingClientRect().bottom+doc.defaultView.scrollY)+8;
                            applyHeight(frame,height);
                        }catch(error){/* El contenido puede no estar disponible durante una navegación. */}
                    };
                    const observeFrame=function(frame){
                        const attach=function(){
                            try{
                                const doc=frame.contentDocument;
                                const content=doc&&(doc.querySelector('.hh-gq,.hh-quotes')||doc.body);
                                if(!content)return;
                                measure(frame);
                                if('ResizeObserver'in window)new ResizeObserver(function(){measure(frame);}).observe(content);
                                if('MutationObserver'in window)new MutationObserver(function(){measure(frame);}).observe(content,{childList:true,subtree:true,attributes:true,characterData:true});
                            }catch(error){/* Se vuelve a conectar en el siguiente evento load. */}
                        };
                        frame.addEventListener('load',attach);
                        attach();
                    };
                    frames.forEach(observeFrame);
                    window.addEventListener('message',function(event){
                        if(event.origin!==window.location.origin||!event.data||event.data.type!=='hh-gq-resize')return;
                        frames.forEach(function(frame){if(frame.contentWindow===event.source)applyHeight(frame,event.data.height);});
                    });
                })();
            </script>";
            echo '</div>';
            return true;
        }

        $itemType = $item instanceof Phone ? 'Phone' : 'Computer';
        $itemId = (int) $item->getID();
        $fields = $item->fields ?? [];
        $native = self::loadNativeAssetInfo($itemType, $itemId);
        $approvedPoints = self::loadApprovedRepairPoints($itemType, $itemId);
        $repairTracking = self::loadLatestRepairTracking($itemType, $itemId);
        $repairCount = self::countRepairRecords($itemType, $itemId);
        $contracts = $native['contracts'];
        // La garantía propia del equipo se calcula aparte del contrato extendido.
        // La fecha de compra es el inicio preferente de la garantía nativa.
        $warrantyStart = self::validDate($native['buy_date'] ?? null)
            ? (string) $native['buy_date']
            : (string) ($native['warranty_date'] ?? '');
        $warrantyMonths = (int) ($native['warranty_duration'] ?? 0);
        $warrantyEnd = self::addMonths($warrantyStart, $warrantyMonths);
        $today = date('Y-m-d');

        $currentContracts = array_values(array_filter(
            $contracts,
            static fn(array $contract): bool => self::isContractCurrent($contract, $today)
        ));

        // El tipo de contrato vigente es la información principal de cobertura.
        // Si no hay contrato vigente, se muestra la garantía propia del equipo si aplica.
        if ($currentContracts !== []) {
            $types = array_values(array_unique(array_filter(array_map(
                static fn(array $contract): string => trim((string) ($contract['contract_type'] ?? '')),
                $currentContracts
            ))));
            $warrantyType = $types !== [] ? implode(', ', $types) : __('Contrato vigente', 'hh');
        } elseif ($warrantyEnd !== '' && $warrantyEnd >= $today) {
            $warrantyType = __('Garantía del equipo', 'hh');
        } else {
            $warrantyType = __('Sin garantía ni contrato vigente', 'hh');
        }


        echo "<div class='container-fluid hh-repairs'>";
        echo "<style>
            .hh-repairs{font-size:12px;line-height:1.22;padding-left:.2rem;padding-right:.2rem}
            .hh-repairs .hh-hero{border:0;border-radius:.55rem;background:linear-gradient(120deg,#17365d,#245b83);color:#fff}
            .hh-repairs .hh-hero .text-muted{color:#d8e6f2!important}
            .hh-repairs .hh-hero .card-body{padding:.3rem .45rem!important}
            .hh-repairs .hh-hero h2{font-size:.9rem;line-height:1.1;margin-bottom:.2rem!important}
            .hh-repairs .hh-asset-detail{height:100%;min-height:0;border:1px solid rgba(255,255,255,.18);border-radius:.25rem;padding:.16rem .28rem;background:rgba(255,255,255,.05)}
            .hh-repairs .hh-detail-label{font-size:.58rem;line-height:1.05;color:#d8e6f2;margin-bottom:.02rem}
            .hh-repairs .hh-asset-detail strong{font-size:.68rem;line-height:1.08;overflow-wrap:anywhere;white-space:normal}
            .hh-repairs .row.g-2{--tblr-gutter-x:.25rem;--tblr-gutter-y:.25rem}
            .hh-repairs .hh-empty{border:1px dashed var(--tblr-border-color,#dce1e7);border-radius:.5rem;padding:1rem;text-align:center}
            .hh-repairs>.card{margin-bottom:.6rem!important}
            .hh-repairs>.card>.card-header{padding:.55rem .8rem}
            .hh-repairs>.card>.card-header .card-title{font-size:.95rem}
            .hh-repairs>.card>.card-body{padding:.65rem .8rem}
            .hh-repairs .nav-tabs .nav-link{padding:.35rem .6rem;font-size:.82rem}
            .hh-repairs [data-hh-panel]{padding-top:.45rem!important}
            .hh-repairs iframe{display:block}
        </style>";

        echo "<div class='card hh-hero mb-2'><div class='card-body p-3'>";
        
        echo "<h2 class='mb-1'>" . self::e(__('Gestión de reparaciones', 'hh')) . "</h2>";
      
        
        echo "<div class='row g-2'>";

        self::assetDetail(__('Número de activo fijo', 'hh'), (string) ($fields['otherserial'] ?? ''));
        self::assetDetail(__('Número de serie', 'hh'), (string) ($fields['serial'] ?? ''));
        self::assetDetail(__('Modelo', 'hh'), (string) ($native['model'] ?? ''));
		self::assetDetail(__('Fecha de compra', 'hh'), self::displayDate($native['buy_date'] ?? null));
        self::assetDetail(__('Valor de compra', 'hh'), self::displayMoney($native['purchase_value'] ?? null));
        self::assetDetail(__('Fin de garantía del equipo', 'hh'), self::displayDate($warrantyEnd));
        self::assetDetail(__('Estado', 'hh'), (string) ($native['status'] ?? ''));
        self::assetDetail(__('Proveedor del contrato', 'hh'), $currentContracts !== [] ? (string) ($currentContracts[0]['contract_supplier'] ?? '') : '—');
        self::assetDetail(__('Tipo de contrato', 'hh'), $currentContracts !== [] ? (string) ($currentContracts[0]['contract_type'] ?? '—') : '—');
        self::assetDetail(__('Inicio de contrato', 'hh'), $currentContracts !== [] ? self::displayDate($currentContracts[0]['begin_date'] ?? null) : '—');
        self::assetDetail(__('Fin de contrato', 'hh'), $currentContracts !== [] ? self::displayDate($currentContracts[0]['contract_end_date'] ?? null) : '—');
        self::assetDetail(__('Puntos usados en reparaciones aprobadas', 'hh'), number_format($approvedPoints, 2, '.', ','));
        self::assetDetail(__('Fecha de última reparación', 'hh'), self::displayDate($repairTracking['returned_at'] ?? null));
        self::assetDetail(__('Fecha de envío al proveedor', 'hh'), self::displayDate($repairTracking['sent_at'] ?? null));
        self::assetDetail(__('Última guía de salida', 'hh'), (string)($repairTracking['guide_number'] ?? '—') ?: '—');
        self::assetDetail(__('Total de reparaciones', 'hh'), (string) $repairCount);
        echo "</div></div></div>";
        RepairWorkflow::renderAssetPanel($item);

        $quotesUrl = '/plugins/hh/front/quotes.php?embedded=1&itemtype=' . rawurlencode($itemType) . '&items_id=' . $itemId;
        $historyUrl = '/plugins/hh/front/history.php?embedded=1&itemtype=' . rawurlencode($itemType) . '&items_id=' . $itemId;
        
        echo "<div class='card mb-2'><div class='card-body p-2'>";
        $tabPrefix = 'hh-repair-' . strtolower($itemType) . '-' . $itemId;
        $quotesTabId = $tabPrefix . '-quotes';
        $historyTabId = $tabPrefix . '-history';
        echo "<style>
            .hh-repair-tabs .hh-tab-radio{position:absolute;opacity:0;pointer-events:none}
            .hh-repair-tabs .hh-tab-label{display:inline-block;margin:0;padding:.28rem .55rem;border:1px solid var(--tblr-border-color,#dce1e7);background:var(--tblr-bg-surface-secondary,#f8fafc);color:var(--tblr-body-color,#334155);cursor:pointer;font-size:.82rem}
            .hh-repair-tabs .hh-tab-label:first-of-type{border-radius:.35rem 0 0 .35rem}
            .hh-repair-tabs .hh-tab-label:last-of-type{border-radius:0 .35rem .35rem 0;margin-left:-1px}
            .hh-repair-tabs .hh-tab-radio:checked + .hh-tab-label{background:var(--tblr-bg-surface,#fff);color:var(--tblr-primary,#206bc4);border-bottom-color:var(--tblr-bg-surface,#fff);font-weight:600;position:relative;z-index:1}
            .hh-repair-tabs .hh-tab-panel{display:none;padding-top:.6rem}
            .hh-repair-tabs input.hh-tab-radio:nth-of-type(1):checked ~ .hh-tab-panels [data-hh-panel='quotes'],
            .hh-repair-tabs input.hh-tab-radio:nth-of-type(2):checked ~ .hh-tab-panels [data-hh-panel='history']{display:block}
            .hh-repair-tabs iframe{display:block;width:100%;border:0}
        </style>";
        echo "<div class='hh-repair-tabs'>";
        echo "<input class='hh-tab-radio' type='radio' name='" . self::e($tabPrefix) . "' id='" . self::e($quotesTabId) . "' checked>";
        echo "<label class='hh-tab-label' for='" . self::e($quotesTabId) . "'>Cotizaciones en borrador</label>";
        echo "<input class='hh-tab-radio' type='radio' name='" . self::e($tabPrefix) . "' id='" . self::e($historyTabId) . "'>";
        echo "<label class='hh-tab-label' for='" . self::e($historyTabId) . "'>Historial</label>";
        echo "<div class='hh-tab-panels'>";
        echo "<div class='hh-tab-panel' data-hh-panel='quotes'><iframe title='Cotizaciones del activo' src='" . self::e($quotesUrl) . "' scrolling='no' style='height:140px' loading='eager'></iframe></div>";
        echo "<div class='hh-tab-panel' data-hh-panel='history'><iframe title='Historial de reparaciones de este activo' src='" . self::e($historyUrl) . "' scrolling='no' style='height:140px' loading='lazy'></iframe></div>";
        echo "</div></div>";
            echo "<script>
                (function(){
                    const root=document.querySelector('.hh-repairs');
                    if(!root)return;
                    const frames=Array.from(root.querySelectorAll("[data-hh-panel='drafts'] iframe,[data-hh-panel='quotes'] iframe"));
                    const applyHeight=function(frame,value){
                        const height=Number(value);
                        if(Number.isFinite(height)&&height>0){
                            const next=Math.max(140,Math.ceil(height));
                            if(Math.abs(frame.clientHeight-next)>2)frame.style.height=next+'px';
                        }
                    };
                    const measure=function(frame){
                        try{
                            const doc=frame.contentDocument;
                            if(!doc)return;
                            const content=doc.querySelector('.hh-gq,.hh-quotes')||doc.body;
                            if(!content)return;
                            const height=Math.max(content.scrollHeight,content.getBoundingClientRect().bottom+doc.defaultView.scrollY)+8;
                            applyHeight(frame,height);
                        }catch(error){/* El contenido puede no estar disponible durante una navegación. */}
                    };
                    const observeFrame=function(frame){
                        const attach=function(){
                            try{
                                const doc=frame.contentDocument;
                                const content=doc&&(doc.querySelector('.hh-gq,.hh-quotes')||doc.body);
                                if(!content)return;
                                measure(frame);
                                if('ResizeObserver'in window)new ResizeObserver(function(){measure(frame);}).observe(content);
                                if('MutationObserver'in window)new MutationObserver(function(){measure(frame);}).observe(content,{childList:true,subtree:true,attributes:true,characterData:true});
                            }catch(error){/* Se vuelve a conectar en el siguiente evento load. */}
                        };
                        frame.addEventListener('load',attach);
                        attach();
                    };
                    frames.forEach(observeFrame);
                    window.addEventListener('message',function(event){
                        if(event.origin!==window.location.origin||!event.data||event.data.type!=='hh-gq-resize')return;
                        frames.forEach(function(frame){if(frame.contentWindow===event.source)applyHeight(frame,event.data.height);});
                    });
                })();
            </script>";
        return true;
    }

    /** Generic native/Asset Definition metadata for the repair header. */
    private static function loadGenericAssetInfo(CommonDBTM $item): array
    {
        global $DB;

        $itemType = $item::getType();
        $itemId = (int) $item->getID();
        $fields = $item->fields ?? [];
        $info = [
            'buy_date' => null, 'warranty_date' => null, 'warranty_duration' => 0,
            'purchase_value' => null, 'manufacturer' => '', 'model' => '',
            'status' => '', 'contracts' => [],
        ];

        $info['manufacturer'] = self::lookupName('glpi_manufacturers', (int) ($fields['manufacturers_id'] ?? 0));
        $info['status'] = Reports::dropdownName('glpi_states', (int) ($fields['states_id'] ?? 0));

        // GLPI native and Asset Definition model dropdowns conventionally expose
        // a field ending in "models_id". Resolve its matching dropdown table.
        foreach ($fields as $fieldName => $fieldValue) {
            if (!is_string($fieldName) || !preg_match('/models_id$/', $fieldName) || (int) $fieldValue < 1) {
                continue;
            }
            $modelTable = 'glpi_' . substr($fieldName, 0, -3);
            if (!$DB->tableExists($modelTable)) {
                continue;
            }
            foreach ($DB->request([
                'SELECT' => ['name'],
                'FROM' => $modelTable,
                'WHERE' => ['id' => (int) $fieldValue],
                'LIMIT' => 1,
            ]) as $modelRow) {
                $info['model'] = (string) ($modelRow['name'] ?? '');
                break 2;
            }
        }

        foreach ($DB->request([
            'SELECT' => ['buy_date', 'warranty_date', 'warranty_duration', 'value'],
            'FROM' => 'glpi_infocoms',
            'WHERE' => ['items_id' => $itemId, 'itemtype' => $itemType],
            'LIMIT' => 1,
        ]) as $infocom) {
            $info['buy_date'] = $infocom['buy_date'] ?? null;
            $info['warranty_date'] = $infocom['warranty_date'] ?? null;
            $info['warranty_duration'] = (int) ($infocom['warranty_duration'] ?? 0);
            $info['purchase_value'] = $infocom['value'] ?? null;
            break;
        }

        foreach ($DB->request([
            'SELECT' => ['contracts_id'],
            'FROM' => 'glpi_contracts_items',
            'WHERE' => ['itemtype' => $itemType, 'items_id' => $itemId],
        ]) as $contractLink) {
            $contractId = (int) ($contractLink['contracts_id'] ?? 0);
            if ($contractId < 1) {
                continue;
            }
            foreach ($DB->request([
                'SELECT' => '*',
                'FROM' => 'glpi_contracts',
                'WHERE' => ['id' => $contractId, 'is_deleted' => 0, 'is_template' => 0],
                'LIMIT' => 1,
            ]) as $contract) {
                $contract['contract_type'] = self::lookupName('glpi_contracttypes', (int) ($contract['contracttypes_id'] ?? 0));
                $contract['contract_supplier'] = self::lookupContractSupplier($contractId);
                $contract['contract_end_date'] = self::addMonths(
                    (string) ($contract['begin_date'] ?? ''),
                    (int) ($contract['duration'] ?? 0)
                );
                $info['contracts'][] = $contract;
                break;
            }
        }
        usort($info['contracts'], static fn(array $a, array $b): int => strcmp(
            (string) ($b['begin_date'] ?? ''),
            (string) ($a['begin_date'] ?? '')
        ));

        return $info;
    }

    /** Sum points from approved repair quotes for this asset only. */
    private static function loadApprovedRepairPoints(string $itemType, int $itemId): float
    {
        global $DB;
        $total = 0.0;
        foreach ($DB->request(['SELECT' => ['total_points'], 'FROM' => 'glpi_plugin_hh_quotes', 'WHERE' => ['itemtype' => $itemType, 'items_id' => $itemId, 'status' => 'approved']]) as $row) {
            $total += (float)($row['total_points'] ?? 0);
        }
        return $total;
    }

    /** Count approved repair quotes linked to this exact asset and valid repair tickets. */
    private static function countRepairRecords(string $itemType, int $itemId): int
    {
        global $DB;

        if ($itemId < 1 || !$DB->tableExists('glpi_plugin_hh_quotes')
            || !$DB->tableExists('glpi_items_tickets')) {
            return 0;
        }

        $count = 0;
        foreach ($DB->request([
            'SELECT' => ['tickets_id'],
            'FROM' => 'glpi_plugin_hh_quotes',
            'WHERE' => [
                'itemtype' => $itemType,
                'items_id' => $itemId,
                'status' => 'approved',
            ],
        ]) as $quote) {
            $ticketId = (int)($quote['tickets_id'] ?? 0);
            if ($ticketId < 1 || !RepairWorkflow::isRepairTicket($ticketId)) {
                continue;
            }

            foreach ($DB->request([
                'SELECT' => ['id'],
                'FROM' => 'glpi_items_tickets',
                'WHERE' => [
                    'tickets_id' => $ticketId,
                    'itemtype' => $itemType,
                    'items_id' => $itemId,
                ],
                'LIMIT' => 1,
            ]) as $link) {
                $count++;
                break;
            }
        }

        return $count;
    }

    /** Latest guide, supplier-send date and confirmed return for this asset from its linked ticket Fields. */
    private static function loadLatestRepairTracking(string $itemType, int $itemId): array
    {
        global $DB;

        // La guía/envío corresponden al ticket más reciente que tenga seguimiento.
        // La fecha de última reparación, en cambio, debe ser el retorno confirmado
        // más reciente de cualquier reparación anterior, no el retorno del envío actual.
        $latestTracking = ['guide_number' => null, 'sent_at' => null, 'returned_at' => null];
        $latestTrackingTicketId = 0;
        $latestReturnTimestamp = 0;

        foreach ($DB->request([
            'SELECT' => ['tickets_id'],
            'FROM' => 'glpi_items_tickets',
            'WHERE' => ['itemtype' => $itemType, 'items_id' => $itemId],
            'ORDER' => ['tickets_id DESC'],
        ]) as $link) {
            $ticketId = (int) ($link['tickets_id'] ?? 0);
            // Never read return dates from ordinary tickets: only the exact
            // FormularioReparacion request origin is part of the repair history.
            if ($ticketId < 1
                || !RepairWorkflow::isRepairTicket($ticketId)
                || !RepairWorkflow::ensureRepairRecord($ticketId, $itemType, $itemId)) {
                continue;
            }

            foreach ($DB->request([
                'SELECT' => ['nmerodeguafield', 'fechaenvioaproveedorfieldtwo', 'fecharecepcionproveedorfieldtwo', 'fecharecepcionguiafieldtwo'],
                'FROM' => 'glpi_plugin_fields_ticketreparacions',
                'WHERE' => [
                    'items_id' => $ticketId,
                    'itemtype' => 'Ticket',
                    'plugin_fields_containers_id' => 15,
                ],
            ]) as $fields) {
                $guide = trim((string) ($fields['nmerodeguafield'] ?? ''));
                $sent = $fields['fechaenvioaproveedorfieldtwo'] ?? null;
                $received = $fields['fecharecepcionproveedorfieldtwo'] ?? null;
                $returned = $fields['fecharecepcionguiafieldtwo'] ?? null;

                if ($latestTrackingTicketId === 0 && ($guide !== '' || self::validDate($sent) || self::validDate($received))) {
                    $latestTracking = [
                        'guide_number' => $guide !== '' ? $guide : null,
                        'sent_at' => self::validDate($sent) ? $sent : null,
                        'returned_at' => null,
                    ];
                    $latestTrackingTicketId = $ticketId;
                }

                if (self::validDate($returned)) {
                    $returnTimestamp = strtotime((string) $returned);
                    if ($returnTimestamp !== false && $returnTimestamp > $latestReturnTimestamp) {
                        $latestReturnTimestamp = $returnTimestamp;
                        $latestTracking['returned_at'] = $returned;
                    }
                }
            }
        }

        return $latestTracking;
    }

    /** Read native GLPI fields through GLPI's DB request API (no direct SQL queries). */
    private static function loadNativeAssetInfo(string $itemType, int $itemId): array
    {
        global $DB;

        $tables = [
            'Phone' => [
                'asset' => 'glpi_phones',
                'model' => 'glpi_phonemodels',
                'model_field' => 'phonemodels_id',
            ],
            'Computer' => [
                'asset' => 'glpi_computers',
                'model' => 'glpi_computermodels',
                'model_field' => 'computermodels_id',
            ],
        ];

        if (!isset($tables[$itemType]) || $itemId < 1) {
            return ['contracts' => []];
        }

        $table = $tables[$itemType];
        $assetTable = $table['asset'];
        $info = [
            'buy_date' => null,
            'use_date' => null,
            'warranty_date' => null,
            'warranty_duration' => 0,
            'warranty_info' => null,
            'purchase_value' => null,
            'warranty_value' => null,
            'suppliers_id' => 0,
            'order_number' => null,
            'bill' => null,
            'manufacturer' => '',
            'model' => '',
            'status' => '',
            'brand' => '',
            'supplier' => '',
            'contracts' => [],
        ];

        // Avoid JOIN/FKEY query-builder edge cases across GLPI versions.
        // Every read uses GLPI's DB request API; no direct SQL query is executed.
        $assetRows = $DB->request([
            'SELECT' => '*',
            'FROM' => $assetTable,
            'WHERE' => [
                'id' => $itemId,
                'is_deleted' => 0,
            ],
            'LIMIT' => 1,
        ]);

        $asset = [];
        foreach ($assetRows as $row) {
            $asset = $row;
            break;
        }

        if ($asset === []) {
            return $info;
        }

        if ($itemType === 'Phone') {
            $info['brand'] = (string) ($asset['brand'] ?? '');
        }
        $info['manufacturer'] = self::lookupName('glpi_manufacturers', (int) ($asset['manufacturers_id'] ?? 0));
        $info['model'] = self::lookupName($table['model'], (int) ($asset[$table['model_field']] ?? 0));
        $info['status'] = self::lookupName('glpi_states', (int) ($asset['states_id'] ?? 0));

        // Purchase and native equipment warranty data.
        $infoRows = $DB->request([
            'SELECT' => '*',
            'FROM' => 'glpi_infocoms',
            'WHERE' => [
                'items_id' => $itemId,
                'itemtype' => $itemType,
            ],
            'LIMIT' => 1,
        ]);

        foreach ($infoRows as $row) {
            $info['buy_date'] = $row['buy_date'] ?? null;
            $info['use_date'] = $row['use_date'] ?? null;
            $info['warranty_date'] = $row['warranty_date'] ?? null;
            $info['warranty_duration'] = (int) ($row['warranty_duration'] ?? 0);
            $info['warranty_info'] = $row['warranty_info'] ?? null;
            $info['purchase_value'] = $row['value'] ?? null;
            $info['warranty_value'] = $row['warranty_value'] ?? null;
            $info['suppliers_id'] = (int) ($row['suppliers_id'] ?? 0);
            $info['order_number'] = $row['order_number'] ?? null;
            $info['bill'] = $row['bill'] ?? null;
            $info['supplier'] = self::lookupName('glpi_suppliers', (int) ($row['suppliers_id'] ?? 0));
            break;
        }

        // Retrieve all associated contracts. Resolve contract type separately to avoid joins.
        $linkRows = $DB->request([
            'SELECT' => ['contracts_id'],
            'FROM' => 'glpi_contracts_items',
            'WHERE' => [
                'itemtype' => $itemType,
                'items_id' => $itemId,
            ],
        ]);

        foreach ($linkRows as $link) {
            $contractId = (int) ($link['contracts_id'] ?? 0);
            if ($contractId < 1) {
                continue;
            }

            $contractRows = $DB->request([
                'SELECT' => '*',
                'FROM' => 'glpi_contracts',
                'WHERE' => [
                    'id' => $contractId,
                    'is_deleted' => 0,
                    'is_template' => 0,
                ],
                'LIMIT' => 1,
            ]);

            foreach ($contractRows as $contract) {
                $contract['contract_id'] = $contractId;
                $contract['contract_name'] = (string) ($contract['name'] ?? '');
                $contract['contract_number'] = (string) ($contract['num'] ?? '');
                $contract['contract_duration_months'] = (int) ($contract['duration'] ?? 0);
                $contract['contract_conditions'] = (string) ($contract['comment'] ?? '');
                $contract['contract_type'] = self::lookupName(
                    'glpi_contracttypes',
                    (int) ($contract['contracttypes_id'] ?? 0)
                );
                $contract['contract_supplier'] = self::lookupContractSupplier($contractId);
                $contract['contract_end_date'] = self::addMonths(
                    (string) ($contract['begin_date'] ?? ''),
                    (int) ($contract['duration'] ?? 0)
                );
                $info['contracts'][] = $contract;
                break;
            }
        }

        usort($info['contracts'], static function (array $a, array $b): int {
            return strcmp(
                (string) ($b['begin_date'] ?? ''),
                (string) ($a['begin_date'] ?? '')
            );
        });

        return $info;
    }

    /** Resolve a native GLPI catalogue name without SQL joins. */
    private static function lookupName(string $table, int $id): string
    {
        global $DB;

        if ($id < 1) {
            return '';
        }

        // Tables are selected only from fixed internal allowlists/call sites.
        $allowedTables = [
            'glpi_manufacturers',
            'glpi_phonemodels',
            'glpi_computermodels',
            'glpi_states',
            'glpi_suppliers',
            'glpi_contracttypes',
        ];
        if (!in_array($table, $allowedTables, true)) {
            return '';
        }

        $rows = $DB->request([
            'SELECT' => ['name'],
            'FROM' => $table,
            'WHERE' => ['id' => $id],
            'LIMIT' => 1,
        ]);

        foreach ($rows as $row) {
            return (string) ($row['name'] ?? '');
        }

        return '';
    }

    /** Resolve supplier linked to a contract through GLPI's native relation table. */
    private static function lookupContractSupplier(int $contractId): string
    {
        global $DB;

        if ($contractId < 1) {
            return '';
        }

        $links = $DB->request([
            'SELECT' => ['suppliers_id'],
            'FROM' => 'glpi_contracts_suppliers',
            'WHERE' => ['contracts_id' => $contractId],
        ]);

        $names = [];
        foreach ($links as $link) {
            $supplierId = (int) ($link['suppliers_id'] ?? 0);
            if ($supplierId > 0) {
                $name = self::lookupName('glpi_suppliers', $supplierId);
                if ($name !== '') {
                    $names[] = $name;
                }
            }
        }

        return implode(', ', array_values(array_unique($names)));
    }

    private static function isContractCurrent(array $contract, string $today): bool
    {
        $start = (string) ($contract['begin_date'] ?? '');
        $end = (string) ($contract['contract_end_date'] ?? '');
        $duration = (int) ($contract['contract_duration_months'] ?? 0);

        if ($start !== '' && $start !== '0000-00-00' && $start > $today) {
            return false;
        }
        if ($duration > 0 && $end !== '' && $end !== '0000-00-00' && $end < $today) {
            return false;
        }
        return true;
    }

    private static function addMonths(string $start, int $months): string
    {
        if (!self::validDate($start) || $months <= 0) {
            return '';
        }
        try {
            return (new \DateTimeImmutable($start))->modify('+' . $months . ' months')->format('Y-m-d');
        } catch (\Throwable $e) {
            return '';
        }
    }

    private static function validDate($value): bool
    {
        return is_scalar($value) && trim((string) $value) !== ''
            && !str_starts_with((string) $value, '0000-00-00');
    }

    private static function displayDate($value): string
    {
        if (!self::validDate($value)) {
            return '—';
        }
        try {
            return (new \DateTimeImmutable((string) $value))->format('Y-m-d');
        } catch (\Throwable $e) {
            return (string) $value;
        }
    }

    private static function displayMoney($value): string
    {
        return is_numeric($value) ? '$' . number_format((float) $value, 2, '.', ',') : '—';
    }

    private static function assetDetail(string $label, string $value): void
    {
        $display = trim($value) !== '' && $value !== '0' ? $value : '—';
        echo "<div class='col-6 col-md-4 col-xl-2'><div class='hh-asset-detail'>";
        echo "<div class='hh-detail-label'>" . self::e($label) . "</div>";
        echo "<strong>" . self::e($display) . "</strong></div></div>";
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}