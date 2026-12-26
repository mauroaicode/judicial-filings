# Contexto del proyecto (Graphify + Repomix)

Este repositorio usa **Graphify** y **Repomix** para compartir conocimiento actualizado entre chats:

1. **Grafo de conocimiento (Graphify)**:
   - Archivo: `graphify-out/graph.json` y resumen `graphify-out/GRAPH_REPORT.md`.
   - Servidor MCP `graphify` disponible en T3 Code para consultar relaciones, llamadas, análisis de impacto (`query_graph`, `shortest_path`, `god_nodes`, `get_neighbors`) sin leer todo el repo.
   - CLI rápido (muy barato en tokens): `graphify def`, `graphify callers`, `graphify callees`, `graphify affected`, `graphify chain`, `graphify god-nodes`.
   - Actualizar grafo: `npm run graphify:update`.
2. **Mapa de código empaquetado (Repomix)**:
   - Archivo: `.repomix/context-map.xml` (comprimido con Tree-sitter + últimos 15 commits).
   - Servidor MCP `repomix` disponible en T3 Code para empaquetar módulos puntuales bajo demanda.
   - Actualizar mapa: `npm run repomix:update`.
3. **Actualizar ambos a la vez**:
   - `npm run context:update`
4. **Regla de seguridad**:
   - Nunca desactivar `security.enableSecurityCheck` ni incluir `.env*` o `docs/conexion-servidor-produccion.md` en ningún paquete o grafo.
5. **Regla transversal de tono y voz (trato de "usted")**:
   - El sistema va dirigido a **profesionales del derecho**. Todo texto visible para usuarios finales (UI en Web/iOS/Android, notificaciones, correos, validaciones, respuestas de Lexa IA y documentación de copy) debe usar **trato formal de "usted"** y **nunca tutear** (`su/sus/ingrese/confirme`, jamás `tu/tus/ingresa/confirma`). Ver detalles en `.agents/rules/judicial-design.md` y `.agents/rules/judicial-backend.md`.
