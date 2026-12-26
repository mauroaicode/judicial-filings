---
trigger: always_on
---

# Reglas Obligatorias de Diseño — NotiJudicial V2

**Always respond in Español**

> **Fuente de verdad detallada:** antes de diseñar en Sketch o implementar UI, consultar siempre `docs/V2/diseno/00-sistema-de-diseno-base.md` y el módulo correspondiente en `docs/V2/diseno/modulos/`.

---

## 1. Regla de los 3 lienzos obligatorios (Web + iOS + Android)

Salvo que el usuario pida explícitamente una sola plataforma (por ejemplo *"solo en iOS"*), **toda pantalla, módulo o flujo nuevo de NotiJudicial V2 debe diseñarse obligatoriamente en los 3 lienzos separados de Sketch**, en **Light + Dark**, sin omitir ninguno y **sin mezclar plataformas dentro del mismo archivo**:

| Plataforma | Archivo Sketch obligatorio | Dimensiones base | Temas | Reglas obligatorias del sistema |
| --- | --- | --- | --- | --- |
| **Web Desktop** | `/Users/mauriciogutierrez/Desktop/NotiJudicial V2.sketch` | `1440 × 1056` (con aviso) · `1440 × 1024` (sin aviso) | **Light + Dark** | Menú morado flotante con **`Versión 2.0.0`** al pie, KPIs Propuesta 3, dock flotante Lexa IA, banner superior corto (`32 px`, solo texto) |
| **iOS 27 & iPadOS 27 (Apple)** | `/Users/mauriciogutierrez/Desktop/NotiJudicial V2 iOS.sketch` | **iPhone Estándar:** `402 × 874` (100 % flujo)<br>**iPhone Compacto (SE):** `375 × 667` (vistas críticas)<br>**iPhone Plegable abierto:** `780 × 920` (vistas maestras 2 col.)<br>**iPad Vertical (11"):** `834 × 1194` (100 % flujo)<br>**iPad Horizontal (11"):** `1194 × 834` (100 % flujo · 2 col.)<br>*(+ CarPlay `800×480` y Watch `208×248` si aplica)* | **Light + Dark** | **Apple HIG:** Dynamic Island en iPhone (barra clásica + Touch ID en SE), barra de estado iPadOS en iPad, Safe Area, **Liquid Glass** real (`BlurType.Glass`), `NavigationSplitView` / 2 columnas en Plegable e **iPad Horizontal** (sin controles sobre el pliegue central en plegables), columna editorial centrada (`max 540–600 px`) en **iPad Vertical**, Sheets nativos (`#fcfbfe` / `#1d1730` al 98 %) |
| **Android 17 (Teléfono + Tablet)** | `/Users/mauriciogutierrez/Desktop/NotiJudicial V2 Android.sketch` | **Teléfono Estándar:** `412 × 915` (100 % flujo)<br>**Teléfono Compacto:** `360 × 780` (vistas críticas)<br>**Plegable abierto:** `840 × 900` (vistas maestras 2 col.)<br>**Tablet Vertical (11"):** `800 × 1280` (100 % flujo)<br>**Tablet Horizontal (11"):** `1280 × 800` (100 % flujo · 2 col.) | **Light + Dark** | **Material 3 Expressive:** Top App Bar, Navigation Bar tonal (`Compact`), `Navigation Rail` + `TwoPane` / `ListDetailPane` 2 columnas en Plegable y **Tablet Horizontal** (sin controles sobre el pliegue central en plegables), columna adaptativa centrada (`max 540–600 dp`) en **Tablet Vertical**, FAB expresivo, Bottom Sheets |

- **Regla de cobertura móvil y tablet (Teléfono Estándar + Compacto + Plegable + Tablet Vertical y Horizontal):**
  - **Teléfono Estándar (`402×874` / `412×915`):** lleva el **100 % de pantallas y sub-estados** del módulo.
  - **Teléfono Compacto (`375×667` iPhone SE · `360×780` Android):** obligatorio en las **vistas críticas de cada módulo** (donde puede haber compresión de espacio, ej. Auth Login/OTP, Inicio, Procesos, Detalle, Lexa). En iPhone SE usar barra clásica sin Dynamic Island y priorizar Touch ID; en `360–375 px` ajustar cajas OTP (`44–46 px`) y padding `12–14 px` para evitar desbordes.
  - **Plegable abierto (`780×920` iOS · `840×900` Android):** obligatorio en las **vistas maestras de cada módulo** con diseño de **2 columnas** (nunca estirar una columna móvil a todo el ancho) y **`>= 48 px` libres sobre el eje/pliegue central**. El modo plegable cerrado ya queda cubierto por Estándar/Compacto.
  - **iPad (`834×1194` Vertical · `1194×834` Horizontal) y Android Tablet (`800×1280` Vertical · `1280×800` Horizontal):** **OBLIGATORIO cubrir el 100 % de los flujos en detalle (mismo nivel de detalle y sub-estados que en teléfono)** dentro de la misma pestaña del módulo en su lienzo correspondiente (`NotiJudicial V2 iOS.sketch` para iPad; `NotiJudicial V2 Android.sketch` para Android Tablet), siempre en **ambas orientaciones (Vertical y Horizontal)** y **Light + Dark**:
    - **Orientación Vertical (Portrait):** layout editorial adaptado a ancho medio (columna centrada máx. `520–600 px` en formularios/auth o grillas 2 columnas en dashboards/listas; **nunca** estirar inputs o botones a 760+ px de borde a borde). En autenticación y formularios cortos, el bloque logo + tarjeta va **centrado también en vertical** (no pegado arriba); el botón de retorno queda arriba a la izquierda y el pie legal abajo.
    - **Orientación Horizontal (Landscape):** layout nativo de **2 columnas** (panel izquierdo de marca/contexto o navegación `NavigationSplitView` / `Navigation Rail` + panel derecho interactivo con el flujo completo), aprovechando el espacio panorámico sin scroll innecesario.
    - **Autenticación en tablet horizontal = mismo diseño del plegable (`00-G`):** panel izquierdo **morado** (degradado de marca, anillos recortados abajo a la derecha, `Logo NotiJudicial Oscuro`, rótulo dorado, título blanco, íconos dorados) también en modo claro; a la derecha el **rótulo, título y descripción centrados por fuera de la tarjeta**, la tarjeta solo con el formulario, la acción secundaria debajo y pie legal centrado.
- **Empresas / Firmas B2B:** cuando se diseñen pantallas exclusivas del portal B2B de firmas, usar `/Users/mauriciogutierrez/Desktop/NotiJudicial Empresas V2.sketch`.

---

## 2. Organización obligatoria dentro de cada `.sketch`

- **1 archivo `.sketch` = 1 plataforma** (nunca mezclar artboards de Web, iOS y Android en el mismo archivo).
- **1 pestaña (página) = 1 módulo funcional** numerado (`00 · Autenticación`, `01 · Inicio`, `02 · Gestión de procesos`, `03 · Detalle del proceso`, `04 · Actuaciones recientes`, `05 · Lexa IA · Chat`, `06 · Lexa IA · Voz en vivo`, etc.).
- Dentro de cada página, agrupar las variantes en **`Group.Section`** alineadas en `x = 0` con **`56 px` de padding interior**, **`50 px` de separación horizontal** entre pantallas y **`100 px` de separación vertical** entre secciones (`0` solapamientos):
  - **Encabezado explicativo obligatorio en cada sección:** tarjeta blanca sólida (`#ffffff`, `r = 20 px`) arriba de las pantallas (con mínimo **`72 px`** libres antes de los artboards para no chocar con sus nombres) que incluya: kicker morado (`14 px` Bold), **título grande en negro puro** (`42 px` Bold `#000000`), **descripción corta del flujo en negro** (`18 px` Regular `#111111`) y pill *"Cuándo aparece"*.
  - **`XX-A`**: Estado con aviso operativo (**Light + Dark** de la plataforma del lienzo).
  - **`XX-B`**: Estado sin aviso operativo (**Desktop Light + Dark** en Web; **Móvil compacto `360×780` Light + Dark** en Android cuando aplique).
  - **`XX-C / D / ...`**: Sub-estados e interacciones (Drawers, Sheets, Popovers, Noticias, Herramientas) en **Light + Dark**.
- **Verificación visual obligatoria:** al crear o modificar pantallas en Sketch, guardar el documento y verificar visualmente con `get_screenshot` que no haya recortes, solapamientos ni problemas de contraste.

---

## 2.5 Pestaña Maestra de Componentes Reutilizables (`99 · Componentes`)

Cada uno de los 3 lienzos maestros (`NotiJudicial V2.sketch`, `NotiJudicial V2 iOS.sketch`, `NotiJudicial V2 Android.sketch`) tiene una pestaña **`99 · Componentes`** con **7 secciones** en **Light + Dark** (`C-01 · Identidad y Logotipos`, `C-02 · Alertas y Feedback`, `C-03 · Botones, Inputs y OTP`, `C-04 · Semáforo Jurídico e Iconografía`, `C-05 · Fondos, Anillos y Halos Ambientales`, `C-06 · Paleta de Colores Oficial y Tokens HEX`, **`C-07 · Estados de Carga (Skeletons Animados)`**):
- **Regla para agentes de diseño:** antes de crear elementos nuevos en una pantalla, **reutilizar exactamente** los logotipos, radares, fondos/anillos/halos radiales (`BrandBackdrop`), alertas, botones, inputs, badges y **skeletons animados (`C-07`)** definidos en `99 · Componentes` de esa plataforma. Si se diseña un componente nuevo reutilizable, **agregarlo también** a `99 · Componentes` en los 3 lienzos.
- **Regla para agentes que programan (Web React, iOS SwiftUI, Android Compose):** antes de codificar vistas de un módulo, **inspeccionar `99 · Componentes`** del lienzo correspondiente (vía Sketch MCP o `docs/V2/diseno/00-sistema-de-diseno-base.md`) y construir/reutilizar los componentes del Design System (`BrandBackdrop`, `AppLogo`, `BrandRadar`, `StatusChip`, `InlineBanner`, `Toast`/`Snackbar`, `PrimaryButton`, `OtpInputField`, `SemaphoreBadge`, `SkeletonShimmer`) en vez de crear estilos ad-hoc pantalla por pantalla.

---

## 3. Reglas de avisos operativos y superficies móviles

- **Tono y voz profesional obligatorio (trato de "usted" — CERO tuteo):**
  - El sistema está dirigido exclusivamente a **profesionales del derecho (abogados y firmas jurídicas en Colombia)**. Todo texto visible para el usuario en Web, iOS, Android, CarPlay, Watch, notificaciones, correos y respuestas de Lexa IA debe usar **tono formal, respetuoso y profesional en tratamiento de "usted"** (*su / sus / usted / ingrese / confirme / actualice / verifique / desee / le recomendamos*).
  - **PROHIBIDO tutear** en cualquier pantalla, botón, placeholder, alerta, tooltip, correo o diálogo de voz/chat (*nunca* usar `tú`, `tu`, `tus`, `ti`, `te`, `eres`, `tienes`, `puedes`, `quieres`, `ingresa`, `confirma`, `actualiza`, `revisa`, `olvidaste`, `perdiste`, `recibiste`, etc.).
  - **Ejemplos obligatorios:**
    - ❌ *"Ingresa tu código"* / *"¿Olvidaste tu contraseña?"* / *"Tus expedientes"* / *"Requieren tu atención"* / *"A tu favor"* / *"Eres demandante"* / *"¿Quieres que lo prepare?"*
    - ✅ *"Ingrese su código"* / *"¿Olvidó su contraseña?"* / *"Sus expedientes"* / *"Requieren su atención"* / *"A su favor"* / *"Rol: Demandante"* (o *"Es demandante"*) / *"¿Desea que lo prepare?"*
- **Copy prohibido y lenguaje humano:**
  - En avisos de caída o intermitencia externa **NUNCA mencionar "Rama Judicial"**. Usar fórmulas neutrales como *"El portal oficial de consulta de procesos presenta intermitencias temporales"*.
  - En los textos visibles para el usuario dentro de cualquier pantalla **NUNCA usar jerga técnica de desarrollo** (`Keychain`, `Android Keystore`, `BiometricPrompt`, `TOTP`, `slug`, `JWT`, `token`, `API`). Usar lenguaje claro y comprensible para abogados (*"guardada de forma segura solo en este teléfono"*, *"código de empresa"*, *"verificación en dos pasos"*). Reservar los nombres técnicos solo para las tarjetas blancas explicativas de sección y los `.md`.
  - **Ninguna nota para programadores dentro de una pantalla** (marcas de *keyframe*, tiempos de animación, nombres de APIs, códigos de flujo como `00-TC`, *fallback*): todo eso va en la tarjeta blanca de la sección.
- **Desktop:** banner superior de `32 px`, solo texto centrado (`#fbf3de` / `#6b4708` en claro; `#2a2015` / `#f5d286` en oscuro). Solo en `01 · Inicio` incluye `Ver más ›` para abrir el Drawer derecho (`440 px`).
- **Mobile iOS 27:** píldora translúcida compacta (`28 px`, 1 línea) debajo del encabezado — nunca sobre la Dynamic Island: `Portal con intermitencias · Ver ›`.
- **Mobile Android 17:** franja tonal Material 3 (`30 px`, 1 línea, radio `12 dp`) debajo de la Top App Bar: `Portal con intermitencias · Detalle`.
- **Sheets / Modales unificados:** usar `#fcfbfe` al `98%` (Light) y `#1d1730` al `98%` (Dark) con desenfoque de fondo (`BlurType.Background`). **Nunca aplicar `BlurType.Glass` sobre velos oscuros** en sheets.
- **Despeje en Mobile:** dejar siempre mínimo **`22 px`** libres entre el último bloque de contenido y la barra de navegación inferior, manteniendo la Tab Bar / Navigation Bar siempre al frente en z-order.
- **Sistema de Alertas y Feedback (Apple HIG + Material 3):**
  - **Estado persistente (`StatusChip`):** píldora compacta informativa (ej. *Dispositivo verificado con 2FA*), **no clickeable** (sin sombra de botón) y siempre con **ícono vectorial** (`checkmark.circle` / `check_circle`), nunca carácter de texto `✓`.
  - **Banner inline de formulario (`InlineBanner`):** alineado a la izquierda con ícono vectorial y **soporte multilínea** (Dynamic Type / correos largos). En recuperación de contraseña usar enmascarado seguro (`l***@g***.co`).
  - **Confirmación temporal (2–3 s):** Toast flotante Liquid Glass en iOS · **Snackbar inferior M3** en Android · Toast esquina superior derecha en Web.
  - **Alert / Dialog bloqueante:** reservar únicamente para decisiones críticas (`Sesión revocada`, `Cuenta bloqueada`).
- **Estados de carga obligatorios (`Skeleton` animado adaptado al tema — `C-07`):**
  - Toda carga de vista, KPIs, tablas, listas de procesos/actuaciones, detalle o directorio del despacho debe usar **Skeleton animado (*shimmer* `1.35 s ease-in-out`)** con la misma geometría del contenido real (sin saltos de layout ni overlays bloqueantes con spinner gigante).
  - **Tokens exactos del shimmer (tinte de marca, nunca gris plano):** Light **`#EAE4F7 → #F7F4FD`** · Dark **`#261F3E → #362D57`**. Respetar siempre *Reducir movimiento* cambiando el barrido por un pulso suave de opacidad (`0.55 ↔ 0.85`).
  - **Acciones puntuales en botones** (enviar formulario, guardar): usar spinner compacto *inline* dentro del propio botón en estado deshabilitado.

---

## 4. Identidad visual, dominio y prohibiciones permanentes

- **Tipografía:** `Source Sans 3` (`400 / 500 / 600`) en toda la interfaz; `Menlo` **solo** para radicados de 23 dígitos y códigos de despacho de 12 dígitos.
- **Iconografía oficial por plataforma (0 % emojis, 0 % look de IA):**
  - **iOS 27 (SwiftUI):** **SF Symbols 6/7** peso `Medium` (`1.5–1.75 pt`), modo `Monochrome` o `Hierarchical`.
  - **Android 17 (Jetpack Compose):** **Material Symbols Rounded** (`weight: 400`, `grade: 0`, `opticalSize: 24dp`, `fill: 0` en reposo y `fill: 1` en ítem activo de Navigation Bar).
  - **Web Desktop (React + Vite):** **Lucide Icons** (`strokeWidth: 1.65–1.75 px`, `round` caps/joins, 100 % monocromo con `currentColor`).
  - **En Sketch:** importar siempre **SVGs vectoriales reales** (`trazo uniforme 1.75–1.8 px`, monocromos). **PROHIBIDO usar emojis Unicode** (`🏛`, `⚖`, `🔑`, `🔒`, `✨`, `📅`, etc.) en cualquier pantalla.
- **Paleta:** lavanda editorial (`#f5f3fb` claro / `#130f20` oscuro), morado de marca (`#532f99` / `#6c42c4`), acento dorado (`#fbb03b` / `#f5b427`), riesgo carmesí editorial suave (`#b9302a` / `#f79ca1`), anillos sutiles del logo en fondo.
- **Prohibiciones estrictas:**
  - NO estética futurista ni fuentes geométricas (`Sora`, `Geist`, `Space Grotesk`).
  - NO franjas decorativas de color en bordes de tarjetas, NO bloques pastel para cifras KPI, NO degradados decorativos de "brillo IA", NO íconos de destellos en recuadros.
  - NO caja blanca detrás del logotipo.
  - NO punto rojo de grabación (`● EN VIVO`) en pantallas de **Lexa IA · Voz en vivo**.
  - NO tiempos en segundos junto a los modos de Lexa IA (`Rápido` vs `Análisis profundo`).
  - NO color rojo/error para cambios de despacho en el Directorio del Despacho (usar tono informativo lavanda suave).
- **Dominio Organización vs. Empresa:** en autenticación y producto existen **Organización** (persona natural o jurídica, flujo estándar) y **Empresa** (portal multi-abogados con validación por código de empresa/slug o NIT + QR); **nunca usar "abogado independiente"**.
- **Logotipo oficial (consistencia obligatoria en Web, iOS y Android):**
  - **Modo Claro:** logotipo oficial a color (radar morado + esfera dorada + `NOTI` dorado + `JUDICIAL.com` morado) sin caja blanca. Cuando se use solo el radar (ej. Splash / ícono), usar el **radar morado oficial con esfera dorada**.
  - **Modo Oscuro:** usar SIEMPRE **`Logo NotiJudicial Oscuro`** (estilo Desktop Dark: **radar en lavanda luminoso `#c4b0ff` con esfera dorada**, `NOTI` dorado `#fbb03b`, `JUDICIAL` blanco `#ffffff`, `.com` lavanda `#cfc4ea`, eslogan `#bfb4dc`). **NUNCA usar el isotipo plano en blanco** en modo oscuro; cuando se use solo el radar en Dark, usar el **`isotipo lavanda`** oficial con esfera dorada.
- **Empresas (B2B):** el logo de la empresa cliente se muestra siempre normalizado a **gris medio opaco** (monocromo translúcido) para evitar choques cromáticos.
- **Lexa IA:** orbe escultórico estilo Mural y sello visible **`Ley 1581 · Sus expedientes nunca entrenan modelos externos`**.
