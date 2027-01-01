/* planob.js — fluxo do Plano B, ajuda de emergência simples e Nível 1 offline. */

(function () {
    'use strict';

    var ETRIP = window.ETRIP || (window.ETRIP = {});
    var CFG = window.ETRIP_PLANOB || {};
    var CHAVE_OFFLINE = 'etrip-planob-offline';
    var CHAVE_DESCARTES = 'etrip-planob-descartes';
    var PISO_PERCENTUAL = 10;
    var MARGEM_EXTRA = 1.10;
    var RAIO_EMERGENCIA_KM = 60;
    var RAIO_TERRA_KM = 6371;
    var INTERVALO_ETAPA_MS = 1800;
    var MINIMO_ETAPA_MS = 1000;
    var FINALIZANDO_MS = 700;
    var ETAPAS_CARREGANDO = [
        ['Conferindo sua posição', 'Validando o ponto informado e a viagem ativa.'],
        ['Consultando carregadores', 'Buscando postos compatíveis e operacionais perto de você.'],
        ['Calculando bateria', 'Estimando a bateria ao chegar em cada posto.'],
        ['Verificando autonomia necessária', 'Conferindo a reserva mínima de 10% em cada alternativa.'],
        ['Conferindo segurança', 'Comparando distância, tempo e posto reserva seguinte.'],
        ['Finalizando', 'Organizando as opções para você escolher.']
    ];
    var timerCarregando = null;
    var ultimaTrocaCarregandoEm = 0;
    var autocompleteLocal = null;
    var cancelarPendenciaLocal = null;
    var sequenciaLocal = 0;

    var estado = {
        viagemAtivaId: CFG.viagem_ativa_id || null,
        completo: !!CFG.completo,
        csrf: CFG.csrf_token || '',
        offline: null,
        descartes: [],
        motivo: null,
        bateria: 0,
        lat: null,
        lon: null,
        localNome: '',
        localLat: null,
        localLon: null,
        ultimoResultado: null,
        ultimaEntrada: null,
        passo: 1
    };

    function escapar(texto) {
        var div = document.createElement('div');
        div.textContent = texto == null ? '' : String(texto);
        return div.innerHTML;
    }

    function numero(valor, casas) {
        var n = Number(valor);
        return isFinite(n)
            ? n.toLocaleString('pt-BR', { minimumFractionDigits: casas, maximumFractionDigits: casas })
            : '—';
    }

    function pontoValido(lat, lon) {
        if (lat === null || lat === undefined || lon === null || lon === undefined) {
            return false;
        }
        if (String(lat).trim() === '' || String(lon).trim() === '') {
            return false;
        }
        var a = Number(lat);
        var b = Number(lon);
        return isFinite(a) && isFinite(b) && a >= -90 && a <= 90 && b >= -180 && b <= 180;
    }

    function atualizarCamposLocal(nome, lat, lon) {
        var campo = document.getElementById('planob-local');
        var cLat = document.getElementById('planob-lat');
        var cLon = document.getElementById('planob-lon');
        if (campo && nome !== undefined && campo.value !== nome) {
            campo.value = nome;
        }
        var validos = pontoValido(lat, lon);
        if (cLat) {
            cLat.value = validos ? Number(lat) : '';
        }
        if (cLon) {
            cLon.value = validos ? Number(lon) : '';
        }
        estado.localNome = campo ? campo.value : (nome || '');
        estado.localLat = validos ? Number(lat) : null;
        estado.localLon = validos ? Number(lon) : null;
    }

    function retaKm(lat1, lon1, lat2, lon2) {
        var rad = Math.PI / 180;
        var dLat = (lat2 - lat1) * rad;
        var dLon = (lon2 - lon1) * rad;
        var a = Math.sin(dLat / 2) * Math.sin(dLat / 2) +
            Math.cos(lat1 * rad) * Math.cos(lat2 * rad) *
            Math.sin(dLon / 2) * Math.sin(dLon / 2);
        return 2 * RAIO_TERRA_KM * Math.asin(Math.min(1, Math.sqrt(a)));
    }

    function lerLocal(chave, alternativo) {
        try {
            var bruto = localStorage.getItem(chave);
            return bruto ? JSON.parse(bruto) : alternativo;
        } catch (e) {
            return alternativo;
        }
    }

    function gravarLocal(chave, valor) {
        try {
            localStorage.setItem(chave, JSON.stringify(valor));
        } catch (e) {
            /* armazenamento indisponível: o Plano B online continua funcionando */
        }
    }

    function limparLocal() {
        try {
            localStorage.removeItem(CHAVE_OFFLINE);
            localStorage.removeItem(CHAVE_DESCARTES);
        } catch (e) {
            /* sem armazenamento local */
        }
        estado.offline = null;
        estado.descartes = [];
    }

    function horaLocal(iso) {
        var d = new Date(iso || Date.now());
        if (isNaN(d.getTime())) {
            return new Date().toLocaleTimeString('pt-BR', { hour: '2-digit', minute: '2-digit' });
        }
        return d.toLocaleTimeString('pt-BR', { hour: '2-digit', minute: '2-digit' });
    }

    function avisoDesatualizado(iso) {
        return 'dados de ' + horaLocal(iso) + ', podem estar desatualizados';
    }

    function sincronizarOffline(dados) {
        if (!dados || !dados.viagem_ativa_id || !dados.geometria || dados.geometria.length < 2) {
            return;
        }
        var reservas = [];
        (dados.paradas || []).forEach(function (parada) {
            if (parada.backup && isFinite(Number(parada.backup.lat)) && isFinite(Number(parada.backup.lon))) {
                reservas.push({
                    posto: parada.backup,
                    km_parada: Number(parada.km_acumulado || 0)
                });
            }
        });
        var backup = {
            id: dados.viagem_ativa_id,
            destino: dados.destino || {},
            geometria: dados.geometria,
            trechos: dados.trechos || [],
            paradas: reservas,
            distancia_km: Number(dados.distancia_km || 0),
            percentual_saida: Number(dados.percentual_saida || 80),
            percentual_chegada: Number(dados.percentual_chegada || 20),
            salvo_em: new Date().toISOString()
        };
        gravarLocal(CHAVE_OFFLINE, backup);
        estado.offline = backup;
        estado.viagemAtivaId = backup.id;
    }

    function projecaoGeometria(geometria, lat, lon) {
        var melhor = { km: 0, distancia_km: Infinity };
        var acumulado = 0;
        for (var i = 0; i < geometria.length - 1; i++) {
            var a = geometria[i];
            var b = geometria[i + 1];
            if (!Array.isArray(a) || !Array.isArray(b) || a.length < 2 || b.length < 2) {
                continue;
            }
            var segmento = retaKm(Number(a[0]), Number(a[1]), Number(b[0]), Number(b[1]));
            var distPontoA = retaKm(Number(a[0]), Number(a[1]), lat, lon);
            var distPontoB = retaKm(Number(b[0]), Number(b[1]), lat, lon);
            if (distPontoA < melhor.distancia_km) {
                melhor = { km: acumulado, distancia_km: distPontoA };
            }
            if (segmento > 0) {
                var t = Math.max(0, Math.min(1,
                    ((distPontoA * distPontoA - distPontoB * distPontoB + segmento * segmento) /
                        (2 * segmento * segmento))
                ));
                var pontoLat = Number(a[0]) + t * (Number(b[0]) - Number(a[0]));
                var pontoLon = Number(a[1]) + t * (Number(b[1]) - Number(a[1]));
                var desvio = retaKm(lat, lon, pontoLat, pontoLon);
                if (desvio < melhor.distancia_km) {
                    melhor = { km: acumulado + t * segmento, distancia_km: desvio };
                }
            }
            acumulado += segmento;
        }
        return melhor;
    }

    /** Taxa média de perda de bateria por km no plano salvo (mesmos trechos auditados). */
    function taxaBateriaPorKm(plano, kmDe, kmAte) {
        var trechos = plano.trechos || [];
        var perda = 0;
        var distancia = 0;
        trechos.forEach(function (trecho) {
            var fim = Number(trecho.km_acumulado || 0);
            var inicio = Math.max(0, fim - Number(trecho.distancia_km || 0));
            if (inicio >= kmDe && fim <= kmAte + 0.01) {
                perda += Math.max(0, Number(trecho.bateria_saida || 0) - Number(trecho.bateria_chegada || 0));
                distancia += Number(trecho.distancia_km || 0);
            }
        });
        if (distancia <= 0) {
            var totalKm = Math.max(1, Number(plano.distancia_km || 0));
            perda = Math.max(0, Number(plano.percentual_saida || 80) - Number(plano.percentual_chegada || 20));
            distancia = totalKm;
        }
        return distancia > 0 ? perda / distancia : 0;
    }

    /**
     * Nível 1 offline: usa SOMENTE o plano original e postos reserva guardados
     * no aparelho, confirmação pela geometria salva. Classificação nunca passa
     * de "com atenção" e sempre avisa que os dados podem estar desatualizados.
     */
    function nivel1Offline(entrada) {
        var plano = estado.offline;
        if (!plano || !plano.paradas || !plano.paradas.length) {
            return {
                nivel: 3,
                classificacao: 'emergencia',
                alternativas: [],
                fonte: 'local',
                avisos: [CFG.texto_dados_desatualizados, CFG.texto_posto_novo],
                orientacoes_emergencia: CFG.orientacoes_emergencia || []
            };
        }
        var descartes = estado.descartes.slice();
        (plano.descartados || []).forEach(function (id) {
            if (descartes.indexOf(Number(id)) === -1) {
                descartes.push(Number(id));
            }
        });
        var projAtual = projecaoGeometria(plano.geometria, entrada.lat, entrada.lon);
        if (projAtual.distancia_km > 40) {
            return {
                nivel: 3,
                classificacao: 'emergencia',
                alternativas: [],
                fonte: 'local',
                avisos: [CFG.texto_dados_desatualizados, CFG.texto_posto_novo],
                orientacoes_emergencia: CFG.orientacoes_emergencia || []
            };
        }
        var kmAtual = projAtual.km;
        var taxa = taxaBateriaPorKm(plano, kmAtual, plano.distancia_km);
        if (entrada.motivo === 'bateria_abaixo_do_previsto') {
            taxa *= MARGEM_EXTRA;
        }
        var candidato = null;
        plano.paradas.forEach(function (item) {
            if (candidato || descartes.indexOf(Number(item.posto.id)) !== -1) {
                return;
            }
            var projPosto = projecaoGeometria(plano.geometria, Number(item.posto.lat), Number(item.posto.lon));
            var kmDistancia = projPosto.km - kmAtual;
            if (kmDistancia <= 0.1 || projPosto.distancia_km > 25) {
                return;
            }
            var chegada = entrada.bateria - taxa * (kmDistancia + projPosto.distancia_km * 2);
            if (chegada < PISO_PERCENTUAL) {
                return;
            }
            candidato = {
                posto: item.posto,
                distancia_km: Math.round((kmDistancia + projPosto.distancia_km * 2) * 10) / 10,
                bateria_chegada: Math.round(chegada),
                tempo_min: Math.max(1, Math.round(kmDistancia / 60 * 60)),
                posto_reserva_seguinte: null,
                classificacao: 'com_atencao',
                motivo_curto: 'Posto reserva guardado no aparelho (sem internet).',
                links: {
                    navegar: '/maps/dir/?api=1&destination=' +
                        encodeURIComponent(item.posto.lat + ',' + item.posto.lon),
                    ver_no_maps: '/maps/search/?api=1&query=' +
                        encodeURIComponent(item.posto.lat + ',' + item.posto.lon)
                },
                fonte: 'local',
                plano_atualizado: null
            };
        });
        if (!candidato) {
            return {
                nivel: 3,
                classificacao: 'emergencia',
                alternativas: [],
                fonte: 'local',
                avisos: [CFG.texto_dados_desatualizados, CFG.texto_posto_novo],
                orientacoes_emergencia: CFG.orientacoes_emergencia || []
            };
        }
        return {
            nivel: 1,
            classificacao: 'com_atencao',
            alternativas: [candidato],
            fonte: 'local',
            avisos: [
                avisoDesatualizado(plano.salvo_em),
                CFG.texto_dados_desatualizados,
                'Sem internet: estimativa local baseada no plano salvo, sem reauditoria agora.',
                CFG.texto_posto_novo
            ],
            orientacoes_emergencia: []
        };
    }

    function botaoHtml(rotulo, classe, atributos) {
        return '<button type="button" class="botao ' + (classe || 'botao--secundario') +
            ' botao--pequeno" ' + (atributos || '') + '>' + escapar(rotulo) + '</button>';
    }

    function dadoHtml(rotulo, valor) {
        return '<div class="planob-dado"><span class="planob-dado__rotulo">' +
            escapar(rotulo) + '</span><span class="planob-dado__valor">' +
            escapar(valor) + '</span></div>';
    }

    function seloHtml(classificacao) {
        var texto = {
            segura: 'Segura',
            com_atencao: 'Com atenção',
            emergencia: 'Emergência'
        }[classificacao] || 'Com atenção';
        return '<span class="planob-selo planob-selo--' + escapar(classificacao) + '">' +
            escapar(texto) + '</span>';
    }

    function cartaoAlternativa(alt, indice) {
        var posto = alt.posto || {};
        var endereco = [posto.endereco, posto.cidade, posto.uf].filter(Boolean).join(' · ');
        var links = alt.links || {};
        var html = '<article class="planob-cartao">';
        html += seloHtml(alt.classificacao);
        html += '<h3 class="planob-cartao__nome">' + escapar(posto.nome || 'Carregador') + '</h3>';
        if (endereco) {
            html += '<p class="planob-cartao__endereco">' + escapar(endereco) + '</p>';
        }
        html += '<div class="planob-cartao__dados">' +
            dadoHtml('Distância', numero(alt.distancia_km, 1) + ' km') +
            dadoHtml('Bateria ao chegar', numero(alt.bateria_chegada, 0) + '%') +
            dadoHtml('Tempo', numero(alt.tempo_min, 0) + ' min') +
            dadoHtml('Situação', posto.status === 'operacional' ? 'Operacional' : 'Confirmar no local') +
            '</div>';
        if (alt.posto_reserva_seguinte) {
            var reserva = alt.posto_reserva_seguinte;
            html += '<p class="planob-cartao__reserva">Posto reserva seguinte: ' +
                escapar(reserva.nome || 'Carregador alternativo') +
                (reserva.endereco ? ' · ' + escapar(reserva.endereco) : '') + '</p>';
        }
        if (alt.motivo_curto) {
            html += '<p class="planob-cartao__motivo">' + escapar(alt.motivo_curto) + '</p>';
        }
        html += '<div class="planob-acoes">';
        if (links.navegar) {
            html += '<a class="botao botao--primario botao--pequeno" href="' + escapar(links.navegar) +
                '" target="_blank" rel="noopener noreferrer" aria-label="Navegar até ' +
                escapar(posto.nome || 'o carregador') + ' no Google Maps">Navegar até aqui</a>';
        }
        if (links.ver_no_maps) {
            html += '<a class="botao botao--secundario botao--pequeno" href="' + escapar(links.ver_no_maps) +
                '" target="_blank" rel="noopener noreferrer" aria-label="Ver ' +
                escapar(posto.nome || 'o carregador') + ' no Google Maps">Ver no Google Maps</a>';
        }
        html += '</div>';
        if (estado.completo && alt.plano_atualizado) {
            html += '<div class="planob-acoes">' +
                botaoHtml('Usar esta alternativa', 'botao--primario', 'data-planob-usar="' + indice + '"') +
                botaoHtml('Fora de uso nesta viagem', 'botao--secundario',
                    'data-planob-descartar="' + escapar(posto.id) + '"') +
                '</div>';
        } else if (estado.completo && !CFG.visitante) {
            html += '<div class="planob-acoes">' +
                botaoHtml('Fora de uso nesta viagem', 'botao--secundario',
                    'data-planob-descartar="' + escapar(posto.id) + '"') +
                '</div>';
        }
        html += '</article>';
        return html;
    }

    function corpoResultado(dados) {
        var html = '<p class="planob-ajuda">' + escapar(CFG.texto_estimativa) + '</p>';
        if (dados.nivel === 3 || (dados.classificacao === 'emergencia')) {
            html += '<section class="planob-emergencia" aria-label="Orientações de emergência">' +
                '<span class="planob-selo planob-selo--emergencia">Emergência</span>' +
                '<h3>Orientações para seguir agora</h3>' +
                '<ol>' + (dados.orientacoes_emergencia || CFG.orientacoes_emergencia || [])
                    .map(function (o) { return '<li>' + escapar(o) + '</li>'; }).join('') +
                '</ol></section>';
        } else {
            html += '<h3 class="planob-resultado-titulo">' +
                escapar(dados.nivel_texto || 'Alternativa encontrada') + '</h3>';
        }
        (dados.alternativas || []).forEach(function (alt, indice) {
            html += cartaoAlternativa(alt, indice);
        });
        if (dados.avisos && dados.avisos.length) {
            html += '<ul class="planob-avisos">' + dados.avisos.map(function (a) {
                return '<li>' + escapar(a) + '</li>';
            }).join('') + '</ul>';
        }
        if (dados.convite_plus) {
            html += '<p class="planob-convite">' + escapar(dados.convite_plus) + '</p>';
        }
        if (!estado.completo && !CFG.visitante) {
            html += '<div class="planob-acoes">' +
                botaoHtml('Ver Plano B completo', 'botao--secundario', 'data-planob-convite') +
                '</div><p class="planob-convite" data-planob-convite-texto hidden></p>';
        }
        html += '<div class="planob-acoes">' +
            botaoHtml('Novo pedido', 'botao--secundario', 'data-planob-reiniciar') +
            '</div>';
        return html;
    }

    function corpoPasso1() {
        estado.passo = 1;
        var chips = Object.keys(CFG.motivos || {}).map(function (chave) {
            return '<button type="button" class="planob-chip" data-planob-motivo="' + escapar(chave) + '">' +
                escapar(CFG.motivos[chave]) + '</button>';
        }).join('');
        return '<div class="planob-etapa">' +
            '<p class="planob-pergunta">O que aconteceu? (opcional)</p>' +
            '<p class="planob-ajuda">Escolha um motivo ou pule. O atendimento funciona da mesma forma.</p>' +
            '<div class="planob-chips">' + chips +
            '<button type="button" class="planob-chip" data-planob-motivo="">Pular</button></div>' +
            '<div class="planob-acoes">' +
            botaoHtml('Continuar', 'botao--primario', 'data-planob-avancar="2"') +
            '</div></div>';
    }

    function ultimaEstimativa() {
        if (estado.offline) {
            var trechos = estado.offline.trechos || [];
            if (trechos.length) {
                return Math.round(Number(trechos[trechos.length - 1].bateria_chegada || 0));
            }
            return Math.round(Number(estado.offline.percentual_saida || 80));
        }
        return 50;
    }

    function corpoPasso2() {
        estado.passo = 2;
        estado.bateria = Math.max(0, Math.min(100, ultimaEstimativa()));
        return '<div class="planob-etapa">' +
            '<p class="planob-pergunta">Qual é a bateria atual do carro?</p>' +
            '<p class="planob-ajuda">Pré-preenchido com a última estimativa da viagem. Ajuste se necessário.</p>' +
            '<span class="planob-bateria-valor" id="planob-bateria-valor">' + estado.bateria + '%</span>' +
            '<label class="sr-only" for="planob-bateria">Bateria atual em porcentagem</label>' +
            '<input type="range" class="planob-slider" id="planob-bateria" min="0" max="100" value="' + estado.bateria + '">' +
            '<div class="planob-acoes">' +
            botaoHtml('Voltar', 'botao--secundario', 'data-planob-avancar="1"') +
            botaoHtml('Continuar', 'botao--primario', 'data-planob-avancar="3"') +
            '</div></div>';
    }

    function corpoPasso3() {
        estado.passo = 3;
        var latAtual = pontoValido(estado.localLat, estado.localLon) ? estado.localLat : '';
        var lonAtual = pontoValido(estado.localLat, estado.localLon) ? estado.localLon : '';
        return '<div class="planob-etapa">' +
            '<p class="planob-pergunta">Onde você está agora?</p>' +
            '<p class="planob-ajuda">Use o GPS ou digite o local, cidade ou endereço. A posição é usada só neste pedido.</p>' +
            '<div class="planob-acoes">' +
            botaoHtml('Usar meu GPS', 'botao--primario', 'data-planob-gps') +
            '</div>' +
            '<div class="campo campo--autocomplete">' +
            '<label class="etiqueta" for="planob-local">Localização atual</label>' +
            '<input class="campo-texto" type="text" id="planob-local" autocomplete="off" spellcheck="false" ' +
            'role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="planob-local-sugestoes" ' +
            'placeholder="Cidade, bairro ou endereço" value="' + escapar(estado.localNome || '') + '">' +
            '<input type="hidden" id="planob-lat" value="' + escapar(latAtual) + '">' +
            '<input type="hidden" id="planob-lon" value="' + escapar(lonAtual) + '">' +
            '<div class="sugestoes" id="planob-local-sugestoes" role="listbox" hidden></div>' +
            '</div>' +
            '<p class="planob-erro" id="planob-erro" role="alert"></p>' +
            '<div class="planob-acoes">' +
            botaoHtml('Voltar', 'botao--secundario', 'data-planob-avancar="2"') +
            botaoHtml('Buscar alternativas', 'botao--primario', 'data-planob-enviar') +
            '</div></div>';
    }

    function cancelarAutocompleteLocal() {
        if (autocompleteLocal) {
            autocompleteLocal();
            autocompleteLocal = null;
        }
    }

    function configurarAutocompleteLocal() {
        cancelarAutocompleteLocal();
        var campo = document.getElementById('planob-local');
        var lista = document.getElementById('planob-local-sugestoes');
        if (!campo || !lista) {
            return;
        }
        var temporizador = null;
        var timerFechar = null;
        var controle = null;
        var sequencia = 0;
        var resultados = [];
        var toque = null;
        var interagindoLista = false;
        var ultimaSelecaoEm = 0;

        function cancelarFechamento() {
            if (timerFechar) {
                clearTimeout(timerFechar);
                timerFechar = null;
            }
        }

        function fechar() {
            cancelarFechamento();
            resultados = [];
            lista.innerHTML = '';
            lista.hidden = true;
            campo.setAttribute('aria-expanded', 'false');
        }

        function buscarCoordenadasLocal(nome, seq) {
            fetch('/api/geocoding.php?modo=search&q=' + encodeURIComponent(nome))
                .then(function (r) { return r.json(); })
                .then(function (dados) {
                    if (seq !== sequenciaLocal) {
                        return;
                    }
                    var encontrados = Array.isArray(dados.resultados) ? dados.resultados : [];
                    for (var i = 0; i < encontrados.length; i++) {
                        var item = encontrados[i] || {};
                        if (pontoValido(item.lat, item.lon)) {
                            if (campo.value.trim() === nome) {
                                atualizarCamposLocal(nome, item.lat, item.lon);
                            }
                            return;
                        }
                    }
                }).catch(function () {
                    /* sem coordenadas: o envio tenta a busca textual ao continuar */
                });
        }

        function selecionar(indice) {
            var item = resultados[Number(indice)];
            if (!item) {
                return;
            }
            var nome = String(item.nome || '').trim();
            if (!nome) {
                return;
            }
            ultimaSelecaoEm = Date.now();
            sequencia++;
            sequenciaLocal++;
            if (temporizador) {
                clearTimeout(temporizador);
                temporizador = null;
            }
            if (controle) {
                controle.abort();
                controle = null;
            }
            fechar();
            if (document.activeElement === campo) {
                campo.blur();
            }
            if (pontoValido(item.lat, item.lon)) {
                atualizarCamposLocal(nome, item.lat, item.lon);
            } else {
                atualizarCamposLocal(nome, null, null);
                buscarCoordenadasLocal(nome, sequenciaLocal);
            }
        }

        function itemDoEvento(evento) {
            var alvo = evento.target;
            if (!alvo || !alvo.closest) {
                return null;
            }
            var botao = alvo.closest('button[data-indice]');
            return botao && lista.contains(botao) ? botao : null;
        }

        function aoSoltar(evento) {
            if (!toque || (evento.pointerId !== undefined && evento.pointerId !== toque.id)) {
                return;
            }
            var pendente = toque;
            toque = null;
            interagindoLista = false;
            if (Math.abs(evento.clientX - pendente.x) <= 10 &&
                Math.abs(evento.clientY - pendente.y) <= 10) {
                selecionar(pendente.indice);
            }
        }

        function aoCancelarToque() {
            toque = null;
            interagindoLista = false;
        }

        campo.addEventListener('input', function () {
            sequenciaLocal++;
            sequencia++;
            if (controle) {
                controle.abort();
                controle = null;
            }
            if (temporizador) {
                clearTimeout(temporizador);
                temporizador = null;
            }
            atualizarCamposLocal(campo.value, null, null);
            fechar();
            var texto = campo.value.trim();
            if (texto.length < 3) {
                return;
            }
            temporizador = setTimeout(function () {
                temporizador = null;
                var pedidoSeq = ++sequencia;
                controle = new AbortController();
                fetch('/api/geocoding.php?modo=autocomplete&q=' + encodeURIComponent(texto), {
                    signal: controle.signal
                }).then(function (r) { return r.json(); }).then(function (dados) {
                    if (pedidoSeq !== sequencia || campo.value.trim() !== texto ||
                        document.activeElement !== campo || interagindoLista) {
                        return;
                    }
                    resultados = Array.isArray(dados.resultados) ? dados.resultados : [];
                    if (!resultados.length) {
                        fechar();
                        return;
                    }
                    lista.innerHTML = resultados.map(function (item, indice) {
                        return '<button type="button" role="option" data-indice="' + indice + '">' +
                            escapar(item && item.nome ? item.nome : 'Local') + '</button>';
                    }).join('');
                    lista.hidden = false;
                    campo.setAttribute('aria-expanded', 'true');
                }).catch(function (e) {
                    if (e && e.name === 'AbortError') {
                        return;
                    }
                    if (pedidoSeq === sequencia && campo.value.trim() === texto) {
                        fechar();
                    }
                });
            }, 250);
        });

        campo.addEventListener('keydown', function (evento) {
            if (evento.key === 'Escape' && !lista.hidden) {
                evento.preventDefault();
                fechar();
                return;
            }
            if (evento.key === 'ArrowDown' && !lista.hidden) {
                var primeiro = lista.querySelector('button[data-indice]');
                if (primeiro) {
                    evento.preventDefault();
                    primeiro.focus();
                }
            }
        });

        lista.addEventListener('pointerdown', function (evento) {
            if (evento.button !== undefined && evento.button !== 0) {
                return;
            }
            var botao = itemDoEvento(evento);
            if (!botao) {
                return;
            }
            cancelarFechamento();
            interagindoLista = true;
            toque = {
                id: evento.pointerId,
                x: evento.clientX,
                y: evento.clientY,
                indice: botao.getAttribute('data-indice')
            };
            evento.preventDefault();
        }, { passive: false });

        lista.addEventListener('focusin', cancelarFechamento);

        lista.addEventListener('click', function (evento) {
            var botao = itemDoEvento(evento);
            if (!botao || Date.now() - ultimaSelecaoEm < 400) {
                return;
            }
            evento.preventDefault();
            selecionar(botao.getAttribute('data-indice'));
        });

        campo.addEventListener('blur', function () {
            cancelarFechamento();
            timerFechar = setTimeout(function () {
                timerFechar = null;
                if (document.activeElement !== campo) {
                    fechar();
                }
            }, 450);
        });

        window.addEventListener('pointerup', aoSoltar);
        window.addEventListener('pointercancel', aoCancelarToque);

        function cancelarPendencia() {
            sequencia++;
            if (temporizador) {
                clearTimeout(temporizador);
                temporizador = null;
            }
            if (controle) {
                controle.abort();
                controle = null;
            }
            fechar();
        }

        cancelarPendenciaLocal = cancelarPendencia;

        autocompleteLocal = function () {
            if (temporizador) {
                clearTimeout(temporizador);
                temporizador = null;
            }
            if (timerFechar) {
                clearTimeout(timerFechar);
                timerFechar = null;
            }
            if (controle) {
                controle.abort();
                controle = null;
            }
            if (cancelarPendenciaLocal === cancelarPendencia) {
                cancelarPendenciaLocal = null;
            }
            window.removeEventListener('pointerup', aoSoltar);
            window.removeEventListener('pointercancel', aoCancelarToque);
        };
    }

    function pontosAnimadosHtml() {
        return '<span class="pontos-carregando" aria-hidden="true">' +
            '<i>.</i><i>.</i><i>.</i>' +
            '</span>';
    }

    function mostrarEtapaCarregando(indice) {
        ultimaTrocaCarregandoEm = Date.now();
        var titulo = document.getElementById('planob-carregando-titulo');
        var texto = document.getElementById('planob-carregando-texto');
        if (titulo) {
            titulo.innerHTML = ETAPAS_CARREGANDO[indice][0] + pontosAnimadosHtml();
        }
        if (texto) {
            texto.textContent = ETAPAS_CARREGANDO[indice][1];
        }
    }

    function pararTimerCarregando() {
        if (timerCarregando) {
            clearInterval(timerCarregando);
            timerCarregando = null;
        }
    }

    function iniciarTimerCarregando() {
        pararTimerCarregando();
        var indice = 0;
        timerCarregando = setInterval(function () {
            if (indice >= ETAPAS_CARREGANDO.length - 1) {
                pararTimerCarregando();
                return;
            }
            indice++;
            mostrarEtapaCarregando(indice);
        }, INTERVALO_ETAPA_MS);
    }

    function finalizarCarregando() {
        pararTimerCarregando();
        var espera = Math.max(0, MINIMO_ETAPA_MS - (Date.now() - ultimaTrocaCarregandoEm));
        return new Promise(function (resolve) {
            setTimeout(function () {
                mostrarEtapaCarregando(ETAPAS_CARREGANDO.length - 1);
                setTimeout(resolve, FINALIZANDO_MS);
            }, espera);
        });
    }

    function corpoCarregando() {
        ultimaTrocaCarregandoEm = Date.now();
        return '<div class="planob-carregando">' +
            '<span class="planob-carregando__texto" id="planob-carregando-titulo" role="status" aria-live="polite">' +
            ETAPAS_CARREGANDO[0][0] + pontosAnimadosHtml() + '</span>' +
            '<p class="planob-ajuda" id="planob-carregando-texto">' + ETAPAS_CARREGANDO[0][1] + '</p>' +
            '<div class="indicador-carregando" aria-hidden="true"><i></i><i></i><i></i></div>' +
            '</div>';
    }

    function renderizar(html) {
        pararTimerCarregando();
        cancelarAutocompleteLocal();
        var corpo = document.getElementById('planob-corpo');
        if (corpo) {
            corpo.innerHTML = html;
        }
        if (estado.passo === 3 && document.getElementById('planob-local')) {
            configurarAutocompleteLocal();
        }
    }

    function mostrarErro(texto) {
        var area = document.getElementById('planob-erro');
        if (area) {
            area.textContent = texto || '';
        } else {
            renderizar('<p class="planob-erro" role="alert">' + escapar(texto) + '</p>' +
                '<div class="planob-acoes">' +
                botaoHtml('Tentar novamente', 'botao--primario', 'data-planob-reiniciar') + '</div>');
        }
    }

    function abrir() {
        if (!estado.viagemAtivaId && CFG.ativo) {
            estado.viagemAtivaId = CFG.viagem_ativa_id;
        }
        if (!estado.offline && CFG.plano_offline) {
            estado.offline = CFG.plano_offline;
        }
        if (ETRIP.abrirFolha) {
            ETRIP.abrirFolha('planob-folha');
        }
        renderizar(corpoPasso1());
    }

    function atualizarBotao() {
        var botao = document.getElementById('planob-botao');
        if (botao) {
            botao.hidden = !estado.viagemAtivaId;
        }
    }

    function incluirStatusViagem(plano) {
        var area = document.getElementById('resultado-area');
        if (!area || !estado.viagemAtivaId) {
            return;
        }
        var existente = document.getElementById('planob-status-linha');
        if (existente) {
            existente.remove();
        }
        // Plano B completo é ETRIP+; Free e visitante têm apenas a ajuda de emergência.
        var rotulo = estado.completo
            ? 'Viagem ativa · Plano B disponível'
            : 'Viagem ativa · Ajuda disponível';
        var linha = document.createElement('div');
        linha.className = 'planob-status-linha';
        linha.id = 'planob-status-linha';
        linha.innerHTML = '<span>' + escapar(rotulo) + '</span>' +
            botaoHtml('Encerrar viagem', 'botao--secundario', 'data-planob-encerrar');
        area.insertBefore(linha, area.firstChild);
    }

    async function postJson(url, corpo) {
        var resposta = await fetch(url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(corpo)
        });
        var dados = await resposta.json().catch(function () { return {}; });
        if (!resposta.ok || dados.erro || dados.ok === false) {
            throw new Error(dados.erro || 'Não foi possível concluir agora. Tente novamente.');
        }
        if (dados.csrf_token) {
            estado.csrf = dados.csrf_token;
        }
        return dados;
    }

    async function resolverLocalizacaoAtual() {
        var campo = document.getElementById('planob-local');
        if (!campo && pontoValido(estado.lat, estado.lon)) {
            return { nome: estado.localNome, lat: Number(estado.lat), lon: Number(estado.lon) };
        }
        var texto = campo ? campo.value.trim() : '';
        var cLat = Number((document.getElementById('planob-lat') || {}).value);
        var cLon = Number((document.getElementById('planob-lon') || {}).value);
        if (texto !== '' && pontoValido(cLat, cLon)) {
            estado.localNome = texto;
            return { nome: texto, lat: cLat, lon: cLon };
        }
        if (!texto) {
            throw new Error('Digite o local, cidade ou endereço, ou use o GPS.');
        }
        if (texto.length < 3) {
            throw new Error('Digite ao menos 3 caracteres para o local ou use o GPS.');
        }
        var resposta;
        try {
            resposta = await fetch('/api/geocoding.php?modo=search&q=' + encodeURIComponent(texto));
        } catch (e) {
            throw new Error('Não foi possível buscar o local agora. Verifique a conexão e tente novamente.');
        }
        var dados = await resposta.json().catch(function () { return {}; });
        if (!resposta.ok || dados.erro) {
            throw new Error(dados.erro || 'Não foi possível encontrar esse local agora. Tente novamente.');
        }
        var resultados = Array.isArray(dados.resultados) ? dados.resultados : [];
        for (var i = 0; i < resultados.length; i++) {
            var item = resultados[i] || {};
            if (pontoValido(item.lat, item.lon)) {
                var nome = String(item.nome || texto).trim() || texto;
                atualizarCamposLocal(nome, item.lat, item.lon);
                return { nome: nome, lat: Number(item.lat), lon: Number(item.lon) };
            }
        }
        throw new Error(dados.aviso || 'Não encontramos esse local. Tente outro endereço.');
    }

    async function enviarPedido() {
        var botao = document.querySelector('[data-planob-enviar]');
        if (botao && botao.disabled) {
            return;
        }
        if (botao) {
            botao.disabled = true;
        }
        var localResolvido;
        try {
            localResolvido = await resolverLocalizacaoAtual();
        } catch (erro) {
            if (botao) {
                botao.disabled = false;
            }
            mostrarErro(erro.message);
            return;
        }
        var lat = Number(localResolvido.lat);
        var lon = Number(localResolvido.lon);
        if (!pontoValido(lat, lon)) {
            if (botao) {
                botao.disabled = false;
            }
            mostrarErro('Não foi possível localizar esse endereço. Tente outro local ou use o GPS.');
            return;
        }
        estado.lat = lat;
        estado.lon = lon;
        var entrada = {
            lat: lat,
            lon: lon,
            bateria: estado.bateria,
            motivo: estado.motivo,
            plano_b_completo: estado.completo
        };
        estado.ultimaEntrada = entrada;
        renderizar(corpoCarregando());
        iniciarTimerCarregando();
        try {
            var dados = await postJson('/api/planob.php', Object.assign({ csrf_token: estado.csrf }, entrada));
            await finalizarCarregando();
            estado.ultimoResultado = dados;
            renderizar(corpoResultado(dados));
        } catch (erro) {
            await finalizarCarregando();
            if (erro instanceof TypeError || !navigator.onLine) {
                var resultadoLocal = nivel1Offline(entrada);
                estado.ultimoResultado = Object.assign({ nivel_texto: 'Nível 1 · posto reserva (offline)' }, resultadoLocal);
                renderizar(corpoResultado(estado.ultimoResultado));
                return;
            }
            renderizar('<p class="planob-erro" role="alert">' + escapar(erro.message) + '</p>' +
                '<div class="planob-acoes">' +
                botaoHtml('Tentar novamente', 'botao--primario', 'data-planob-reenviar') + '</div>');
        }
    }

    async function usarAlternativa(indice) {
        var resultado = estado.ultimoResultado || {};
        var alternativas = resultado.alternativas || [];
        if (!alternativas[indice] || !alternativas[indice].plano_atualizado) {
            return;
        }
        try {
            var resposta = await postJson('/api/viagem_escolher.php', {
                csrf_token: estado.csrf,
                alternativa_indice: indice
            });
            if (resposta.plano && ETRIP.desenharResultado) {
                ETRIP.desenharResultado(resposta.plano);
                sincronizarOffline(resposta.plano);
                incluirStatusViagem(resposta.plano);
            }
            if (ETRIP.fecharFolhas) {
                ETRIP.fecharFolhas();
            }
        } catch (erro) {
            mostrarErro(erro.message);
        }
    }

    async function descartarPosto(postoId) {
        try {
            var resposta = await postJson('/api/viagem_descartar.php', {
                csrf_token: estado.csrf,
                posto_id: Number(postoId),
                motivo: estado.motivo || 'carregador_fora_do_ar'
            });
            if (resposta.descartado) {
                if (estado.descartes.indexOf(Number(postoId)) === -1) {
                    estado.descartes.push(Number(postoId));
                }
                gravarLocal(CHAVE_DESCARTES, estado.descartes);
                if (estado.ultimaEntrada) {
                    await enviarPedido();
                }
            } else if (resposta.convite_plus) {
                renderizar('<p class="planob-convite">' + escapar(resposta.convite_plus) + '</p>');
            }
        } catch (erro) {
            mostrarErro(erro.message);
        }
    }

    async function encerrarViagem() {
        pararTimerCarregando();
        try {
            await postJson('/api/viagem_encerrar.php', { csrf_token: estado.csrf });
        } catch (e) {
            /* encerra localmente mesmo sem conexão */
        }
        estado.viagemAtivaId = null;
        estado.ultimoResultado = null;
        estado.ultimaEntrada = null;
        estado.bateria = 0;
        // Sem viagem ativa: a folha não pode reativar a viagem encerrada.
        CFG.ativo = false;
        CFG.viagem_ativa_id = null;
        CFG.plano_offline = null;
        limparLocal();
        atualizarBotao();
        var linha = document.getElementById('planob-status-linha');
        if (linha) {
            linha.remove();
        }
        if (ETRIP.fecharFolhas) {
            ETRIP.fecharFolhas();
        }
        var area = document.getElementById('resultado-area');
        if (area) {
            var existente = area.querySelector('.planob-ajuda--encerrada');
            if (existente) {
                existente.remove();
            }
            area.insertAdjacentHTML('afterbegin',
                '<p class="planob-ajuda planob-ajuda--encerrada">Viagem encerrada. Dados locais do Plano B removidos deste aparelho.</p>');
        }
    }

    function localizar() {
        if (!navigator.geolocation) {
            mostrarErro('GPS indisponível neste aparelho. Digite o local ou endereço.');
            return;
        }
        var area = document.getElementById('planob-erro');
        if (area) {
            area.textContent = 'Obtendo localização...';
        }
        if (cancelarPendenciaLocal) {
            cancelarPendenciaLocal();
        } else {
            var lista = document.getElementById('planob-local-sugestoes');
            if (lista) {
                lista.innerHTML = '';
                lista.hidden = true;
            }
        }
        navigator.geolocation.getCurrentPosition(function (pos) {
            var lat = Number(pos.coords.latitude);
            var lon = Number(pos.coords.longitude);
            if (!pontoValido(lat, lon)) {
                mostrarErro('Não foi possível obter uma localização válida. Digite o local ou endereço.');
                return;
            }
            var seq = ++sequenciaLocal;
            atualizarCamposLocal('Minha localização', lat, lon);
            if (area) {
                area.textContent = '';
            }
            fetch('/api/geocoding.php?modo=reverse&lat=' + encodeURIComponent(lat) +
                '&lon=' + encodeURIComponent(lon)).then(function (r) {
                return r.json();
            }).then(function (dados) {
                if (seq !== sequenciaLocal) {
                    return;
                }
                var primeiro = (dados && Array.isArray(dados.resultados) ? dados.resultados[0] : null) || {};
                var nome = String(primeiro.nome || '').trim() || 'Minha localização';
                var campo = document.getElementById('planob-local');
                if (campo) {
                    campo.value = nome;
                }
                estado.localNome = nome;
            }).catch(function () {
                /* mantém "Minha localização" com as coordenadas do GPS */
            });
        }, function () {
            mostrarErro('Não foi possível usar o GPS. Digite o local ou endereço.');
        }, { enableHighAccuracy: false, timeout: 10000, maximumAge: 60000 });
    }

    ETRIP.planob = {
        ativar: function (dados) {
            if (dados && dados.viagem_ativa_id) {
                estado.viagemAtivaId = dados.viagem_ativa_id;
                sincronizarOffline(dados);
            }
            if (dados && dados.csrf_token) {
                estado.csrf = dados.csrf_token;
            }
            atualizarBotao();
            incluirStatusViagem(dados);
        },
        /* Chamado por calculo.js ao desenhar o resultado de api/calcular.php. */
        botaoIniciarViagemHtml: function (dados) {
            if (dados && dados.viagem_ativa_id) {
                this.ativar(dados);
            } else {
                incluirStatusViagem(dados);
            }
            return '';
        },
        limparDadosLocais: limparLocal,
        encerrarViagem: encerrarViagem
    };

    document.addEventListener('DOMContentLoaded', function () {
        estado.offline = lerLocal(CHAVE_OFFLINE, CFG.plano_offline || null);
        estado.descartes = lerLocal(CHAVE_DESCARTES, []);
        if (CFG.ativo && estado.offline && !estado.viagemAtivaId) {
            estado.viagemAtivaId = estado.offline.id;
        }
        if (CFG.ativo && !estado.offline) {
            estado.offline = CFG.plano_offline || null;
        }
        atualizarBotao();
        incluirStatusViagem(null);

        var botao = document.getElementById('planob-botao');
        if (botao) {
            botao.addEventListener('click', abrir);
        }

        // "Encerrar viagem" fica em #resultado-area (fora da folha), então o
        // clique é tratado no documento para funcionar em qualquer lugar.
        document.addEventListener('click', function (evento) {
            var gatilho = evento.target.closest ? evento.target.closest('[data-planob-encerrar]') : null;
            if (!gatilho) {
                return;
            }
            evento.preventDefault();
            encerrarViagem();
        });

        var corpo = document.getElementById('planob-corpo');
        if (!corpo) {
            return;
        }
        corpo.addEventListener('click', function (evento) {
            var alvo = evento.target.closest('button');
            if (!alvo) {
                return;
            }
            if (alvo.hasAttribute('data-planob-motivo')) {
                var valor = alvo.getAttribute('data-planob-motivo');
                estado.motivo = valor === '' ? null : valor;
                corpo.querySelectorAll('[data-planob-motivo]').forEach(function (chip) {
                    chip.removeAttribute('selecionado');
                });
                if (valor !== '') {
                    alvo.setAttribute('selecionado', '');
                }
                return;
            }
            if (alvo.hasAttribute('data-planob-avancar')) {
                var passo = alvo.getAttribute('data-planob-avancar');
                if (passo === '2') {
                    renderizar(corpoPasso2());
                } else if (passo === '3') {
                    renderizar(corpoPasso3());
                } else {
                    renderizar(corpoPasso1());
                }
                return;
            }
            if (alvo.hasAttribute('data-planob-gps')) {
                localizar();
                return;
            }
            if (alvo.hasAttribute('data-planob-enviar') || alvo.hasAttribute('data-planob-reenviar')) {
                enviarPedido();
                return;
            }
            if (alvo.hasAttribute('data-planob-usar')) {
                usarAlternativa(Number(alvo.getAttribute('data-planob-usar')));
                return;
            }
            if (alvo.hasAttribute('data-planob-descartar')) {
                descartarPosto(alvo.getAttribute('data-planob-descartar'));
                return;
            }
            if (alvo.hasAttribute('data-planob-reiniciar')) {
                renderizar(corpoPasso1());
                return;
            }
            if (alvo.hasAttribute('data-planob-convite')) {
                var texto = corpo.querySelector('[data-planob-convite-texto]');
                if (texto) {
                    texto.textContent = CFG.texto_convite_plus || '';
                    texto.hidden = false;
                }
                return;
            }
        });

        corpo.addEventListener('input', function (evento) {
            if (evento.target && evento.target.id === 'planob-bateria') {
                estado.bateria = Number(evento.target.value);
                var etiqueta = document.getElementById('planob-bateria-valor');
                if (etiqueta) {
                    etiqueta.textContent = estado.bateria + '%';
                }
            }
        });
    });
})();
