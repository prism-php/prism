<p align="center">
  <img src="assets/prism-logo.webp" />
</p>

<p align="center">
    <a href="https://packagist.org/packages/prism-php/prism">
        <img src="https://poser.pugx.org/prism-php/prism/d/total.svg" alt="Total Downloads">
    </a>
    <a href="https://packagist.org/packages/prism-php/prism">
        <img src="https://poser.pugx.org/prism-php/prism/v/stable.svg" alt="Latest Stable Version">
    </a>
    <a href="https://packagist.org/packages/prism-php/prism">
        <img src="https://poser.pugx.org/prism-php/prism/license.svg" alt="License">
    </a>
</p>

# Prism

Prism is a powerful Laravel package for integrating Large Language Models (LLMs) into your applications. It provides a fluent interface for generating text, handling multi-step conversations, and utilizing tools with various AI providers. This way, you can focus on developing outstanding AI applications for your users without getting lost in the technical intricacies.

> **Working on this package?** Read **[`AGENTS.md`](AGENTS.md)** first — the boundary
> this package has to hold, the gates that must be green, and the traps that have
> already caught someone.
> `@link AGENTS.md`

## Official Documentation

Official documentation can be found on the [Prism website](https://prismphp.com).

## Known limits

- On Anthropic, a stored content block of a type Prism does not know is sent as it is stored.
- On the OpenAI Responses API, only messages, reasoning and function calls of a reply are sent back. Other items are left out, without an error.
- The provider may still bill a reply that Prism refuses.
- When the only approval request for a call names it by its second id (`resultId`, the `call_id` on OpenAI Responses), the reason of a denial is not passed on. The call does not run, and the model reads "No approval response provided". The same holds when a stored step has no approval request for the call. Let the approval request name the call by its own id.
- When the list of approval requests in a stored step holds a null, a request that would act on the answers ends in a PHP error before any tool runs. Store only approval requests in that list.
- Keep approval ids as text, exactly as the request gave them. An id that is handled as a number can lose digits: a denial may then not count, and an approval may count for another request.
- When two steps have a call with the same `id` and the earlier call already has its output, a further result with both ids of the earlier call, stored after the later step, counts for the later call: that call does not run, and with providers that are not sent the second id the model reads the result as its own. Store each result once, directly after its step.
- A late no to an earlier request does not stop a later request under a different call id or with other arguments. Deny the later request itself if its call must not run. Answer or close the earlier request before your app lets the model ask again.
- In two more cases a late no to an earlier question does not stop the same call in a later step. The first: the earlier call has a stored result, and the approval id of its question was used again in another request, which was approved before the later step. The second: the result of the earlier call was lost after a yes, and the call was then denied with a reason. Prism then stores `Tool call has no stored result, it may have run`, followed by the reason, and a second, late no is passed over. Use each approval id in one approval request only. Deny the later request itself if its call must not run.

## Code of Conduct

While we aren't affiliated with Laravel, we follow the Laravel [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct). We expect you to abide by these guidelines as well.

## Authors

This library is created by [TJ Miller](https://tjmiller.me) with contributions from the [Open Source Community](https://github.com/prism-php/prism/graphs/contributors).

## License

The MIT License (MIT). Please see [License File](LICENSE) for more information.
