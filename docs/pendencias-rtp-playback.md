# Pendências de cadência do playback RTP

Revisão de código avaliada em 30/11/2026: `b5343c07ccbff8bc4806dca729f98c4e03ed708f`. A fila ordena esperas por prazo monotônico, mantém a ordem de chegada em empates e permite cancelar antes da liberação.

- [ ] **Média a 10 ms.** Na comparação com a v19-exact, 183 de 188 séries da candidata passaram. O piso de 9 ms foi respeitado, mas uma média no kernel chegou a 10,699 ms para o limite de 10,5 ms. Repetir com custo isolado, constante e alternado, observando emissão e kernel separadamente.
- [ ] **Cauda a 20 ms.** Na mesma comparação, passaram 22 de 25 séries de sessão única e 19 de 24 pernas concorrentes. Medir do vencimento do timer até o retorno do worker à CPU e do retorno até o envio. Preservar os critérios atuais de p99, deriva, piso e ausência de rajadas depois de atrasos.
- [ ] **Reproduzir o efeito do ambiente.** Coletar o tempo do worker em fila de execução e o CPU steal durante cada ensaio. Há atrasos já presentes na emissão. Os dados disponíveis não permitem atribuir sua causa exclusivamente ao PHP, ao kernel ou ao hipervisor.
- [ ] **Cobertura do runtime.** O workflow MediaChannel usa pcg729 v1.1.8. Cobrir também o timerfd nativo do v1.1.9 e a regressão de ordenação e cancelamento no CI, preservando a cobertura do caminho de fallback.

Uma campanha a 20 ms confirmou a entrega bidirecional de RTP sob carga. A matriz isolada de 10 e 20 ms continua sendo a referência para aceitar as garantias de cadência.
