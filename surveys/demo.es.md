---
title: Demo de MarkSurvey: todos los tipos de campo
description: Encuesta de ejemplo con todos los tipos de campo.
minutes: 3
---

# @welcome

![Un archivo Markdown se convierte en un formulario web accesible](demo.png)

Esta página es un **simple archivo Markdown**. Muestra todos los tipos de campo de MarkSurvey; consulte la [guía del formato](https://github.com/Doctorrr/php-markdown-survey/blob/main/docs/FORMAT.md).

- Las respuestas se guardan mientras escribe.
- Puede cambiar de idioma sin perderlas.

## Sobre usted

Puede responder brevemente.

- [text*] name | Su nombre | Cómo prefiere que le llamemos
- [email*] email | Correo electrónico | Solo lo usamos para responder a esta encuesta
- [tel] phone | Teléfono | Con el código de país

## Su empresa

- [url*] site | Sitio web principal | Un enlace o un nombre en redes sociales
- [urls] links | Otros enlaces | Un enlace por campo
- [number:1-100000] employees | Número de empleados | De 1 a 100000
- [select*] offer | ¿Qué vende? | Elija lo principal
  - products: Productos
  - services: Servicios
  - both: Ambos
- [radio] format | ¿Cómo trabaja con los clientes?
  - online: En línea
  - offline: En persona
  - mixed: De ambas formas
- [checkboxes] channels | ¿Cómo le encuentran los clientes? | Elija todas las opciones que correspondan
  - search: Buscadores
  - ads: Publicidad
  - referral: Recomendaciones
  - social: Redes sociales
- [checkbox] suppliers | Ahora buscamos proveedores

## Su opinión

- [scale:1-5*] difficulty | ¿Qué tan difícil es encontrar clientes nuevos? | 1 es fácil, 5 es muy difícil
- [textarea] pain | ¿Qué es lo más difícil? | Hasta 1500 caracteres

## Consentimiento

- [consent] consent | Acepto el tratamiento de mis datos. Sustituya este texto y enlace su propio PDF: `[política](privacy.pdf)`
- [consent_invite] consent_invite | Envíenme una invitación cuando se lance el servicio

# @thanks

Sus respuestas se han guardado. Este texto admite **Markdown** y [enlaces](https://github.com/Doctorrr/php-markdown-survey).

Puede volver en este navegador y cambiar sus respuestas.

# @agent-prompt

Rellena la encuesta de esta página con la herramienta «fill_survey».
Usa solo datos sobre mí y mi empresa que ya conozcas o que yo confirme. Pregúntame lo que falte.
No inventes respuestas, no marques las casillas de consentimiento y no envíes el formulario: yo lo revisaré y lo enviaré.
